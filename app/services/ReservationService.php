<?php
/**
 * app/services/ReservationService.php
 * Rules for reservations and queue numbers.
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

    const ID_TYPES = ['Senior Citizen ID', 'PWD ID', 'Solo Parent ID', 'Pregnancy certificate', 'Other government ID'];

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

    /** Mask all but the last 4 characters, for views that should not show full personal data. */
    public static function mask(?string $value): string
    {
        $value = (string) $value;
        if ($value === '') {
            return '';
        }
        return str_repeat('*', max(0, mb_strlen($value) - 4)) . mb_substr($value, -4);
    }

    /**
     * Validate and book one reservation.
     * @param array $in   category, name, contact, id_type, id_no, quantity, date, notes, confirm_dup
     * @param array $lim  kg (limit per regular/priority customer), sacks (limit per sack customer),
     *                    advance (days ahead allowed), open and close ('H:i')
     * @return array{ok:bool,errors:string[],needs_confirm:bool,id:int,queue_no:string}
     */
    public static function create(PDO $pdo, array $in, string $by, array $lim): array
    {
        $out = ['ok' => false, 'errors' => [], 'needs_confirm' => false, 'id' => 0, 'queue_no' => ''];
        $err = [];

        $catKey = (string) ($in['category'] ?? '');
        $cat    = self::CATEGORIES[$catKey] ?? null;
        if (!$cat) {
            $err[] = 'Choose the type of reservation.';
        }

        $name = trim((string) ($in['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
            $err[] = 'Enter the consumer\'s full name (2 to 80 characters).';
        }

        $contact = preg_replace('/[\s\-().]/', '', trim((string) ($in['contact'] ?? '')));
        if ($contact !== '' && !preg_match('/^\+?\d{7,13}$/', $contact)) {
            $err[] = 'The contact number looks wrong. Use digits only, for example 09171234567, or leave it empty.';
            $contact = '';
        }

        $idType = trim((string) ($in['id_type'] ?? ''));
        $idNo   = strtoupper(preg_replace('/\s+/', '', trim((string) ($in['id_no'] ?? ''))));
        if ($idType !== '' && !in_array($idType, self::ID_TYPES, true)) {
            $err[] = 'Choose the ID from the list.';
            $idType = '';
        }
        if ($idNo !== '' && !preg_match('/^[A-Z0-9\-\/]{4,40}$/', $idNo)) {
            $err[] = 'The ID number should be 4 to 40 letters or digits.';
            $idNo = '';
        }
        if ($idNo !== '' && $idType === '') {
            $err[] = 'Choose which ID the number belongs to.';
        }
        if ($catKey === 'priority' && ($idType === '' || $idNo === '')) {
            $err[] = 'Priority reservations need the ID type and number, so the window can verify them.';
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

        $notes = trim((string) ($in['notes'] ?? ''));
        if (mb_strlen($notes) > 255) {
            $err[] = 'The notes are longer than 255 characters.';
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
            $av = self::availability($pdo);
            if ($av['available'] !== null && $kg > $av['available']) {
                $out['errors'][] = 'Only ' . number_format(max(0, $av['available']), 0) . ' kg of rice can still be reserved ('
                    . number_format($av['stock'], 0) . ' kg on hand, ' . number_format($av['committed'], 0) . ' kg already reserved).';
                return $out;
            }

            // The same person (phone or ID) cannot hold a second reservation for the day.
            $conds = [];
            $params = [$date];
            if ($contact !== '') {
                $conds[] = 'contact = ?';
                $params[] = $contact;
            }
            if ($idNo !== '') {
                $conds[] = 'id_no = ?';
                $params[] = $idNo;
            }
            if ($conds) {
                $st = $pdo->prepare(
                    "SELECT queue_no FROM reservations WHERE queue_date = ? AND status IN ('queued','serving','released')
                     AND (" . implode(' OR ', $conds) . ') LIMIT 1'
                );
                $st->execute($params);
                if ($dup = $st->fetchColumn()) {
                    $out['errors'][] = 'This phone number or ID already has queue number ' . $dup . ' for ' . date('F j', strtotime($date)) . '. One reservation per person per day.';
                    return $out;
                }
            }

            // Same name alone is only a warning: two people can share a name.
            if (empty($in['confirm_dup'])) {
                $st = $pdo->prepare(
                    "SELECT queue_no FROM reservations WHERE queue_date = ? AND LOWER(consumer_name) = LOWER(?)
                     AND status IN ('queued','serving','released') LIMIT 1"
                );
                $st->execute([$date, $name]);
                if ($dup = $st->fetchColumn()) {
                    $out['needs_confirm'] = true;
                    $out['errors'][] = 'Someone named ' . $name . ' already has queue number ' . $dup . ' for ' . date('F j', strtotime($date))
                        . '. If this is a different person, tick the box to continue.';
                    return $out;
                }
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
                        (queue_date, queue_no, seq, category, consumer_name, contact, id_type, id_no, commodity,
                         quantity_kg, sacks, channel, notes, status, created_by, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'walk_in', ?, 'queued', ?, NOW())"
                )->execute([
                    $date, $queueNo, $seq, $catKey, $name,
                    $contact !== '' ? $contact : null,
                    $idType !== '' ? $idType : null,
                    $idNo !== '' ? $idNo : null,
                    self::COMMODITY, $kg, $sacks,
                    $notes !== '' ? $notes : null,
                    substr($by, 0, 30),
                ]);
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

        return ['ok' => true, 'errors' => [], 'needs_confirm' => false, 'id' => $id, 'queue_no' => $queueNo];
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