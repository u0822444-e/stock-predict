<?php
/**
 * app/services/ReservationService.php
 * Rules for reservations and queue numbers.
 *
 * No personal data is collected. A reservation belongs to a coupon control
 * number (the number NFA prints on its coupons) and the consumer is called by
 * queue number. A coupon can hold only one queued, serving or released
 * reservation, which is what stops the same coupon being used twice.
 *
 * Rice available to reserve = stock on hand (InventoryService) minus rice
 * already promised to queued reservations dated today or later. When no
 * opening stock is on file the stock check is skipped, not guessed.
 *
 * All rules live here, not in the page, so an online reservation channel or
 * the Queueing and Release module goes through the same checks.
 */
class ReservationService
{
    const COMMODITY = 'Rice';
    const SACK_KG   = 50;

    const CATEGORIES = [
        'regular'  => ['label' => 'Regular',  'prefix' => 'R', 'unit' => 'kg',    'hint' => 'Household purchase by weight'],
        'sack'     => ['label' => 'Sack',     'prefix' => 'S', 'unit' => 'sacks', 'hint' => 'Whole 50 kg sacks'],
        'priority' => ['label' => 'Priority', 'prefix' => 'P', 'unit' => 'kg',    'hint' => 'Senior citizen, PWD, solo parent or pregnant'],
    ];

    /**
     * Rice that can still be promised.
     * @return array{stock:?float,committed:float,available:?float}
     */
    public static function availability(PDO $pdo): array
    {
        $stock = null;
        try {
            $all = InventoryService::stockOnHand($pdo);
            if (isset($all[self::COMMODITY]) && $all[self::COMMODITY]['since'] !== null) {
                $stock = $all[self::COMMODITY]['kg'];
            }
        } catch (Throwable $ex) {
            // inventory not set up: stock is unknown
        }

        $st = $pdo->prepare(
            "SELECT COALESCE(SUM(quantity_kg), 0) FROM reservations
             WHERE commodity = ? AND status IN ('queued', 'serving') AND queue_date >= ?"
        );
        $st->execute([self::COMMODITY, date('Y-m-d')]);
        $committed = (float) $st->fetchColumn();

        return ['stock' => $stock, 'committed' => $committed, 'available' => $stock === null ? null : $stock - $committed];
    }

    /**
     * Validate and book one reservation.
     * @param array $in   category, coupon, quantity, date, eligibility_checked (priority only)
     * @param array $lim  kg (limit per regular/priority coupon), sacks (limit per sack coupon),
     *                    advance (days ahead allowed), open and close ('H:i')
     * @return array{ok:bool,errors:string[],id:int,queue_no:string}
     */
    public static function create(PDO $pdo, array $in, string $by, array $lim): array
    {
        $out = ['ok' => false, 'errors' => [], 'id' => 0, 'queue_no' => ''];
        $err = [];

        $catKey = (string) ($in['category'] ?? '');
        $cat    = self::CATEGORIES[$catKey] ?? null;
        if (!$cat) {
            $err[] = 'Choose the type of reservation.';
        }

        // Spaces are dropped. For the one-coupon rule dashes and slashes are ignored too, so
        // "nfa 100234", "NFA-100234" and "NFA100234" are all the same coupon.
        $coupon    = strtoupper(preg_replace('/\s+/', '', (string) ($in['coupon'] ?? '')));
        $couponKey = preg_replace('/[^A-Z0-9]/', '', $coupon);
        if (!preg_match('/^[A-Z0-9][A-Z0-9\-\/]{3,29}$/', $coupon) || strlen($couponKey) < 4) {
            $err[] = 'Enter the coupon control number exactly as printed (4 to 30 letters, digits or dashes).';
            $coupon = $couponKey = '';
        }

        if ($catKey === 'priority' && empty($in['eligibility_checked'])) {
            $err[] = 'Tick the box to confirm you checked the consumer\'s proof of priority eligibility.';
        }

        $date = trim((string) ($in['date'] ?? ''));
        $d = DateTime::createFromFormat('!Y-m-d', $date);
        $today = date('Y-m-d');
        if (!$d || $d->format('Y-m-d') !== $date) {
            $err[] = 'Enter a valid date.';
            $date = '';
        } elseif ($date < $today) {
            $err[] = 'The date cannot be in the past.';
        } elseif ($date > date('Y-m-d', strtotime('+' . max(0, (int) $lim['advance']) . ' days'))) {
            $err[] = $lim['advance'] > 0
                ? 'Reservations can only be made up to ' . (int) $lim['advance'] . ' day' . ($lim['advance'] == 1 ? '' : 's') . ' ahead.'
                : 'Reservations can only be made for today.';
        } elseif ($date === $today && date('H:i') >= $lim['close']) {
            $err[] = 'The windows closed at ' . date('g:i A', strtotime($lim['close'])) . ' today. Reserve for another day.';
        }

        $qtyText = trim((string) ($in['quantity'] ?? ''));
        $kg = 0.0;
        $sacks = null;
        if ($cat && $catKey === 'sack') {
            if (!ctype_digit($qtyText) || (int) $qtyText < 1) {
                $err[] = 'Enter the number of sacks (a whole number, at least 1).';
            } elseif ((int) $qtyText > $lim['sacks']) {
                $err[] = 'The limit is ' . (int) $lim['sacks'] . ' sack' . ($lim['sacks'] == 1 ? '' : 's') . ' per reservation.';
            } else {
                $sacks = (int) $qtyText;
                $kg    = $sacks * self::SACK_KG;
            }
        } elseif ($cat) {
            $qtyText = str_replace(',', '', $qtyText);
            if (!preg_match('/^\d+(\.\d{1,2})?$/', $qtyText) || (float) $qtyText <= 0) {
                $err[] = 'Enter the quantity in kg (a number above 0).';
            } elseif ((float) $qtyText > $lim['kg']) {
                $err[] = 'The limit is ' . rtrim(rtrim(number_format($lim['kg'], 2), '0'), '.') . ' kg per customer.';
            } else {
                $kg = (float) $qtyText;
            }
        }

        if ($err) {
            $out['errors'] = $err;
            return $out;
        }

        // One reservation at a time, so stock and numbers cannot be double-booked.
        if (!(int) $pdo->query("SELECT GET_LOCK('nfa_reserve', 5)")->fetchColumn()) {
            $out['errors'][] = 'The system is busy. Try again in a moment.';
            return $out;
        }

        try {
            // One coupon, one reservation: refuse a coupon that is already waiting or has been used.
            $st = $pdo->prepare(
                "SELECT queue_no, queue_date, status FROM reservations
                 WHERE coupon_key = ? AND status IN ('queued','serving','released') LIMIT 1"
            );
            $st->execute([$couponKey]);
            if ($dup = $st->fetch(PDO::FETCH_ASSOC)) {
                $when = date('F j', strtotime($dup['queue_date']));
                $out['errors'][] = $dup['status'] === 'released'
                    ? 'Coupon ' . $coupon . ' has already been used (' . $dup['queue_no'] . ' on ' . $when . ').'
                    : 'Coupon ' . $coupon . ' already has queue number ' . $dup['queue_no'] . ' for ' . $when . '. Cancel that reservation first if it was a mistake.';
                return $out;
            }

            $av = self::availability($pdo);
            if ($av['available'] !== null && $kg > $av['available']) {
                $out['errors'][] = 'Only ' . number_format(max(0, $av['available']), 0) . ' kg of rice can still be reserved ('
                    . number_format($av['stock'], 0) . ' kg on hand, ' . number_format($av['committed'], 0) . ' kg already reserved).';
                return $out;
            }

            $pdo->beginTransaction();
            try {
                $st = $pdo->prepare('SELECT last_no FROM reservation_counters WHERE queue_date = ? AND category = ? FOR UPDATE');
                $st->execute([$date, $catKey]);
                $last = $st->fetchColumn();
                if ($last === false) {
                    $seq = 1;
                    $pdo->prepare('INSERT INTO reservation_counters (queue_date, category, last_no) VALUES (?, ?, 1)')->execute([$date, $catKey]);
                } else {
                    $seq = (int) $last + 1;
                    $pdo->prepare('UPDATE reservation_counters SET last_no = ? WHERE queue_date = ? AND category = ?')->execute([$seq, $date, $catKey]);
                }
                $queueNo = $cat['prefix'] . '-' . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);

                $pdo->prepare(
                    "INSERT INTO reservations
                        (queue_date, queue_no, seq, category, coupon_no, coupon_key, commodity,
                         quantity_kg, sacks, channel, status, created_by, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'walk_in', 'queued', ?, NOW())"
                )->execute([$date, $queueNo, $seq, $catKey, $coupon, $couponKey, self::COMMODITY, $kg, $sacks, substr($by, 0, 30)]);
                $id = (int) $pdo->lastInsertId();
                $pdo->commit();
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $ex;
            }
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('nfa_reserve')");
        }

        return ['ok' => true, 'errors' => [], 'id' => $id, 'queue_no' => $queueNo];
    }

    /**
     * Withdraw a waiting reservation. The rice it held becomes available again.
     * @return array{ok:bool,error:string,queue_no:string}
     */
    public static function cancel(PDO $pdo, int $id, string $reason, string $by): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 255) {
            return ['ok' => false, 'error' => 'Give a reason for cancelling (3 to 255 characters).', 'queue_no' => ''];
        }
        $st = $pdo->prepare('SELECT queue_no, status FROM reservations WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            return ['ok' => false, 'error' => 'That reservation no longer exists.', 'queue_no' => ''];
        }
        if ($r['status'] !== 'queued') {
            $why = $r['status'] === 'cancelled' ? 'has already been cancelled' : 'is already being served or released and cannot be cancelled here';
            return ['ok' => false, 'error' => $r['queue_no'] . ' ' . $why . '.', 'queue_no' => $r['queue_no']];
        }
        $pdo->prepare(
            "UPDATE reservations SET status = 'cancelled', cancelled_by = ?, cancelled_at = NOW(), cancel_reason = ? WHERE id = ? AND status = 'queued'"
        )->execute([substr($by, 0, 30), $reason, $id]);
        return ['ok' => true, 'error' => '', 'queue_no' => $r['queue_no']];
    }

    /** One reservation, plus how many are still waiting ahead of it in the same line. */
    public static function find(PDO $pdo, int $id): ?array
    {
        $st = $pdo->prepare('SELECT * FROM reservations WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            return null;
        }
        $st = $pdo->prepare(
            "SELECT COUNT(*) FROM reservations WHERE queue_date = ? AND category = ? AND status = 'queued' AND seq < ?"
        );
        $st->execute([$r['queue_date'], $r['category'], $r['seq']]);
        $r['ahead'] = (int) $st->fetchColumn();
        return $r;
    }
}