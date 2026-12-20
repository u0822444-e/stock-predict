<?php
/**
 * app/services/QueueService.php
 * What happens at the windows: calling numbers, skipping, no-shows and releasing rice.
 *
 * Who is called next: the priority line first, then everyone else in the order
 * their reservation was made. A number that was skipped goes behind numbers
 * that were not. Only reservations dated today are served.
 *
 * A release does three things as one step, or none of them:
 *   1. checks the coupon number the consumer shows against the reservation,
 *   2. posts a "release" entry to the inventory ledger, which takes the rice
 *      out of stock (and refuses if that much is not on hand),
 *   3. marks the reservation released.
 * The "nfa_queue" and "nfa_stock" locks keep two windows from taking the same
 * number or the same last kilograms.
 */
class QueueService
{
    const MAX_SKIPS = 2;   // after this many skips the number must be marked no-show

    /** Run $fn while holding a named lock. */
    private static function locked(PDO $pdo, string $name, callable $fn): array
    {
        if (!(int) $pdo->query('SELECT GET_LOCK(' . $pdo->quote($name) . ', 5)')->fetchColumn()) {
            return ['ok' => false, 'error' => 'The system is busy. Try again in a moment.'];
        }
        try {
            return $fn();
        } finally {
            $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote($name) . ')');
        }
    }

    private static function fail(string $message, array $extra = []): array
    {
        return ['ok' => false, 'error' => $message] + $extra;
    }

    /** The number currently being served at a window, if any. */
    public static function serving(PDO $pdo, int $window): ?array
    {
        $st = $pdo->prepare(
            "SELECT * FROM reservations WHERE queue_date = ? AND status = 'serving' AND window_no = ? ORDER BY called_at DESC LIMIT 1"
        );
        $st->execute([date('Y-m-d'), $window]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Waiting numbers for today in the order they will be called. */
    public static function waiting(PDO $pdo, array $lines, int $limit = 30): array
    {
        $lines = array_values(array_intersect($lines, array_keys(ReservationService::CATEGORIES)));
        if (!$lines) {
            return [];
        }
        $in = implode(',', array_fill(0, count($lines), '?'));
        $st = $pdo->prepare(
            "SELECT * FROM reservations WHERE queue_date = ? AND status = 'queued' AND category IN ($in)
             ORDER BY (category = 'priority') DESC, skips ASC, id ASC LIMIT " . (int) $limit
        );
        $st->execute(array_merge([date('Y-m-d')], $lines));
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Call the next waiting number in the lines this window serves. */
    public static function callNext(PDO $pdo, int $window, array $lines, string $by): array
    {
        return self::locked($pdo, 'nfa_queue', function () use ($pdo, $window, $lines, $by) {
            if (self::serving($pdo, $window)) {
                return self::fail('Finish or return the number you are serving first.');
            }
            $next = self::waiting($pdo, $lines, 1);
            if (!$next) {
                return self::fail('Nobody is waiting in the lines this window serves.');
            }
            return self::claim($pdo, $next[0], $window, $by);
        });
    }

    /** Call one particular number: a queue number (R-003) or a coupon number. */
    public static function callNumber(PDO $pdo, int $window, string $query, string $by): array
    {
        $query = strtoupper(preg_replace('/\s+/', '', $query));
        if ($query === '') {
            return self::fail('Enter a queue number or a coupon number.');
        }
        // "r3", "R-3" and "R-003" all mean the same queue number
        if (preg_match('/^([A-Z])-?(\d{1,4})$/', $query, $m) && in_array($m[1], array_column(ReservationService::CATEGORIES, 'prefix'), true)) {
            $queueNo = $m[1] . '-' . str_pad($m[2], 3, '0', STR_PAD_LEFT);
            $where = 'queue_no = ?';
            $arg = $queueNo;
        } else {
            $where = 'coupon_key = ?';
            $arg = preg_replace('/[^A-Z0-9]/', '', $query);
        }

        return self::locked($pdo, 'nfa_queue', function () use ($pdo, $window, $by, $where, $arg) {
            if (self::serving($pdo, $window)) {
                return self::fail('Finish or return the number you are serving first.');
            }
            $st = $pdo->prepare("SELECT * FROM reservations WHERE queue_date = ? AND $where AND status <> 'cancelled' ORDER BY id DESC LIMIT 1");
            $st->execute([date('Y-m-d'), $arg]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) {
                return self::fail('No reservation for today matches that number.');
            }
            if ($r['status'] === 'released') {
                return self::fail($r['queue_no'] . ' has already been released.');
            }
            if ($r['status'] === 'serving') {
                return self::fail($r['queue_no'] . ' is already being served at Window ' . (int) $r['window_no'] . '.');
            }
            return self::claim($pdo, $r, $window, $by);
        });
    }

    private static function claim(PDO $pdo, array $r, int $window, string $by): array
    {
        $up = $pdo->prepare(
            "UPDATE reservations SET status = 'serving', window_no = ?, called_by = ?, called_at = NOW()
             WHERE id = ? AND status = 'queued'"
        );
        $up->execute([$window, substr($by, 0, 30), (int) $r['id']]);
        if ($up->rowCount() !== 1) {
            return self::fail('That number was just taken. Call again.');
        }
        return ['ok' => true, 'error' => '', 'id' => (int) $r['id'], 'queue_no' => $r['queue_no']];
    }

    /** The consumer is not at the window: put the number back in line, behind those not yet called. */
    public static function skip(PDO $pdo, int $id, int $window): array
    {
        $r = self::mine($pdo, $id, $window);
        if (!$r['ok']) {
            return $r;
        }
        $row = $r['row'];
        if ((int) $row['skips'] >= self::MAX_SKIPS) {
            return self::fail($row['queue_no'] . ' has already been skipped ' . self::MAX_SKIPS . ' times. Mark it as a no-show instead.');
        }
        $pdo->prepare(
            "UPDATE reservations SET status = 'queued', skips = skips + 1, window_no = NULL, called_by = NULL, called_at = NULL
             WHERE id = ? AND status = 'serving' AND window_no = ?"
        )->execute([$id, $window]);
        return ['ok' => true, 'error' => '', 'queue_no' => $row['queue_no'], 'skips' => (int) $row['skips'] + 1];
    }

    /**
     * Call the number again (the consumer did not hear). The waiting-area display announces
     * it again because the call time changes.
     */
    public static function recall(PDO $pdo, int $id, int $window): array
    {
        $r = self::mine($pdo, $id, $window);
        if (!$r['ok']) {
            return $r;
        }
        $pdo->prepare(
            "UPDATE reservations SET called_at = GREATEST(NOW(), called_at + INTERVAL 1 SECOND)
             WHERE id = ? AND status = 'serving' AND window_no = ?"
        )->execute([$id, $window]);
        return ['ok' => true, 'error' => '', 'queue_no' => $r['row']['queue_no']];
    }

    /** The consumer never came: cancel the reservation, which frees the rice and the coupon. */
    public static function noShow(PDO $pdo, int $id, int $window, string $by): array
    {
        $r = self::mine($pdo, $id, $window);
        if (!$r['ok']) {
            return $r;
        }
        $pdo->prepare(
            "UPDATE reservations SET status = 'cancelled', cancelled_by = ?, cancelled_at = NOW(), cancel_reason = ?
             WHERE id = ? AND status = 'serving' AND window_no = ?"
        )->execute([substr($by, 0, 30), 'No-show at Window ' . $window, $id, $window]);
        return ['ok' => true, 'error' => '', 'queue_no' => $r['row']['queue_no']];
    }

    /** A reservation that is being served at this window, or the reason it is not. */
    private static function mine(PDO $pdo, int $id, int $window): array
    {
        $st = $pdo->prepare('SELECT * FROM reservations WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return self::fail('That reservation no longer exists.');
        }
        if ($row['status'] === 'released') {
            return self::fail($row['queue_no'] . ' has already been released.');
        }
        if ($row['status'] !== 'serving') {
            return self::fail($row['queue_no'] . ' is not being served any more.');
        }
        if ((int) $row['window_no'] !== $window) {
            return self::fail($row['queue_no'] . ' is being served at Window ' . (int) $row['window_no'] . ', not here.');
        }
        return ['ok' => true, 'error' => '', 'row' => $row];
    }

    /**
     * Hand over the rice.
     * @param string $qtyText kg for regular and priority; a whole number of sacks for the sack line
     * @return array{ok:bool,error:string,mismatch?:bool,queue_no?:string,txn_no?:string,kg?:float}
     */
    public static function release(PDO $pdo, int $id, int $window, string $couponInput, string $qtyText, string $by): array
    {
        return self::locked($pdo, 'nfa_stock', function () use ($pdo, $id, $window, $couponInput, $qtyText, $by) {
            $m = self::mine($pdo, $id, $window);
            if (!$m['ok']) {
                return $m;
            }
            $r = $m['row'];

            // The number on the coupon in the consumer's hand must be the one the reservation was made for.
            $key = preg_replace('/[^A-Z0-9]/', '', strtoupper($couponInput));
            if ($r['coupon_key'] !== '' && $key !== $r['coupon_key']) {
                return self::fail('The coupon number does not match ' . $r['queue_no'] . '. Check the coupon, or send the consumer back to the front desk.',
                    ['mismatch' => true, 'queue_no' => $r['queue_no']]);
            }

            $qtyText = trim($qtyText);
            if ($r['category'] === 'sack') {
                if (!ctype_digit($qtyText) || (int) $qtyText < 1) {
                    return self::fail('Enter the number of sacks handed over (a whole number, at least 1).');
                }
                if ((int) $qtyText > (int) $r['sacks']) {
                    return self::fail('This reservation is for ' . (int) $r['sacks'] . ' sack' . ((int) $r['sacks'] === 1 ? '' : 's') . '. You cannot release more than was reserved.');
                }
                $sacks = (int) $qtyText;
                $kg    = $sacks * ReservationService::SACK_KG;
            } else {
                $qtyText = str_replace(',', '', $qtyText);
                if (!preg_match('/^\d+(\.\d{1,2})?$/', $qtyText) || (float) $qtyText <= 0) {
                    return self::fail('Enter the quantity handed over in kg (a number above 0).');
                }
                $kg = (float) $qtyText;
                $sacks = null;
                if ($kg > (float) $r['quantity_kg'] + 0.001) {
                    return self::fail('This reservation is for ' . rtrim(rtrim(number_format((float) $r['quantity_kg'], 2), '0'), '.') . ' kg. You cannot release more than was reserved.');
                }
            }

            $pdo->beginTransaction();
            try {
                $posted = InventoryService::record($pdo, [
                    'type'      => 'release',
                    'commodity' => $r['commodity'],
                    'date'      => date('Y-m-d'),
                    'quantity'  => number_format($kg, 2, '.', ''),
                    'sacks'     => $sacks === null ? '' : (string) $sacks,
                    'party'     => 'Window ' . $window,
                    'reference' => $r['queue_no'],
                    'remarks'   => '',
                ], $by, 0, ['system' => true]);

                if (!$posted['ok']) {
                    $pdo->rollBack();
                    return self::fail(implode(' ', $posted['errors']));
                }

                $up = $pdo->prepare(
                    "UPDATE reservations SET status = 'released', released_kg = ?, released_at = NOW(), released_by = ?, release_txn = ?
                     WHERE id = ? AND status = 'serving' AND window_no = ?"
                );
                $up->execute([$kg, substr($by, 0, 30), $posted['txn_no'], $id, $window]);
                if ($up->rowCount() !== 1) {
                    $pdo->rollBack();
                    return self::fail($r['queue_no'] . ' was changed by someone else. Nothing was released.');
                }
                $pdo->commit();
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $ex;
            }

            return ['ok' => true, 'error' => '', 'queue_no' => $r['queue_no'], 'txn_no' => $posted['txn_no'], 'kg' => $kg];
        });
    }

    /** For each window 1..$count: what it is serving right now. */
    public static function overview(PDO $pdo, int $count): array
    {
        $out = array_fill(1, $count, null);
        $st = $pdo->prepare("SELECT * FROM reservations WHERE queue_date = ? AND status = 'serving' ORDER BY called_at");
        $st->execute([date('Y-m-d')]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $w = (int) $r['window_no'];
            if (array_key_exists($w, $out)) {   // not isset(): an idle window's slot is null
                $out[$w] = $r;
            }
        }
        return $out;
    }

    /**
     * Everything the waiting-area display shows, as plain data. Only queue numbers and line
     * names: no coupon numbers, no staff names.
     * "event" changes every time a window calls a number (or calls it again), which is how the
     * display knows when to announce.
     */
    public static function snapshot(PDO $pdo, int $windowCount, array $hours): array
    {
        $cats = ReservationService::CATEGORIES;

        $windows = [];
        foreach (self::overview($pdo, $windowCount) as $no => $r) {
            $windows[] = [
                'no'    => (int) $no,
                'queue' => $r ? $r['queue_no'] : null,
                'line'  => $r ? $cats[$r['category']]['label'] : null,
                'event' => $r ? $r['id'] . '|' . strtotime($r['called_at']) : null,
            ];
        }

        $next = [];
        foreach (self::waiting($pdo, array_keys($cats), 8) as $r) {
            $next[] = ['queue' => $r['queue_no'], 'line' => $cats[$r['category']]['label']];
        }

        $st = $pdo->prepare("SELECT category, COUNT(*) FROM reservations WHERE queue_date = ? AND status = 'queued' GROUP BY category");
        $st->execute([date('Y-m-d')]);
        $counts = $st->fetchAll(PDO::FETCH_KEY_PAIR);
        $waiting = ['total' => 0];
        foreach (array_keys($cats) as $key) {
            $waiting[$key] = (int) ($counts[$key] ?? 0);
            $waiting['total'] += $waiting[$key];
        }

        return [
            'epoch'   => time(),
            'date'    => date('l, F j, Y'),
            'open'    => date('H:i') >= $hours['open'] && date('H:i') < $hours['close'],
            'hours'   => date('g:i A', strtotime($hours['open'])) . ' to ' . date('g:i A', strtotime($hours['close'])),
            'windows' => $windows,
            'next'    => $next,
            'waiting' => $waiting,
        ];
    }

    /** Releases made today (optionally for one window), newest first, plus totals per window. */
    public static function releasedToday(PDO $pdo, ?int $window, int $limit = 15): array
    {
        $where = "queue_date = ? AND status = 'released'" . ($window ? ' AND window_no = ?' : '');
        $args  = $window ? [date('Y-m-d'), $window] : [date('Y-m-d')];

        $st = $pdo->prepare("SELECT * FROM reservations WHERE $where ORDER BY released_at DESC, id DESC LIMIT " . (int) $limit);
        $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        $st = $pdo->prepare("SELECT window_no, COUNT(*) AS n, SUM(released_kg) AS kg FROM reservations WHERE $where GROUP BY window_no");
        $st->execute($args);
        $totals = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $totals[(int) $t['window_no']] = ['n' => (int) $t['n'], 'kg' => (float) $t['kg']];
        }
        return ['rows' => $rows, 'totals' => $totals];
    }
}