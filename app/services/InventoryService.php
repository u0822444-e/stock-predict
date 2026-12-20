<?php
/**
 * app/services/InventoryService.php
 * Rules for the inventory ledger (inventory_transactions).
 *
 * Stock on hand for a commodity =
 *     latest recorded month-end stock in stock_history
 *   + posted ledger movements dated after that month.
 * With no history on file the ledger is summed from zero and the caller is told
 * there is no opening stock.
 *
 * Every rule that protects the books lives here, not in the page, so a future
 * Release module records through the same checks.
 */
class InventoryService
{
    /**
     * sign   +1 adds to stock, -1 removes it
     * column the stock_history column the month's total is closed into
     * entry  true = an encoder can type it in; false = posted by another module
     *        (releases are posted by the Window page, one per consumer)
     */
    const TYPES = [
        'receive_farmer' => ['label' => 'Received from farmers',          'short' => 'From farmers',  'sign' =>  1, 'prefix' => 'RF', 'commodity' => 'Palay', 'party' => 'Farmer',                  'column' => 'incoming_kg',   'entry' => true],
        'to_mill'        => ['label' => 'Sent to mill',                   'short' => 'To mill',       'sign' => -1, 'prefix' => 'SM', 'commodity' => 'Palay', 'party' => 'Mill',                    'column' => 'milling_in_kg', 'entry' => true],
        'from_mill'      => ['label' => 'Received from mill (milled rice)', 'short' => 'From mill',   'sign' =>  1, 'prefix' => 'RM', 'commodity' => 'Rice',  'party' => 'Mill',                    'column' => 'milling_out_kg', 'entry' => true],
        'release'        => ['label' => 'Released to consumers',          'short' => 'To consumers',  'sign' => -1, 'prefix' => 'RC', 'commodity' => 'Rice',  'party' => 'Window',                  'column' => 'outgoing_kg',   'entry' => false],
    ];

    const MAX_KG        = 5000000;   // one weighing above this is certainly a typing error
    const BACKDATE_DAYS = 7;         // how far back an entry may be dated

    /** Commodities that can be entered: anything already on file plus the usual two. */
    public static function commodities(PDO $pdo): array
    {
        $list = ['Palay', 'Rice'];
        foreach ($pdo->query('SELECT DISTINCT commodity FROM stock_history') as $r) {
            $list[] = $r['commodity'];
        }
        foreach ($pdo->query('SELECT DISTINCT commodity FROM inventory_transactions') as $r) {
            $list[] = $r['commodity'];
        }
        $list = array_values(array_unique($list));
        sort($list);
        return $list;
    }

    /**
     * Stock on hand per commodity.
     * @return array<string,array{kg:float,since:?string}> since = month of the recorded stock used as the starting point, or null
     */
    public static function stockOnHand(PDO $pdo): array
    {
        $base = [];
        $rows = $pdo->query(
            'SELECT h.commodity, h.period, h.ending_stock_kg
             FROM stock_history h
             JOIN (SELECT commodity, MAX(period) AS p FROM stock_history WHERE ending_stock_kg IS NOT NULL GROUP BY commodity) m
               ON m.commodity = h.commodity AND m.p = h.period'
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $base[$r['commodity']] = ['period' => $r['period'], 'kg' => (float) $r['ending_stock_kg']];
        }

        $stock = [];
        foreach ($base as $c => $b) {
            $stock[$c] = ['kg' => $b['kg'], 'since' => substr($b['period'], 0, 7)];
        }

        $moves = $pdo->query(
            "SELECT commodity, type, txn_date, SUM(quantity_kg) AS q
             FROM inventory_transactions WHERE status = 'posted'
             GROUP BY commodity, type, txn_date"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($moves as $m) {
            $c = $m['commodity'];
            if (!isset($stock[$c])) {
                $stock[$c] = ['kg' => 0.0, 'since' => null];
            }
            if ($stock[$c]['since'] !== null && substr($m['txn_date'], 0, 7) <= $stock[$c]['since']) {
                continue;   // already part of the recorded month-end stock
            }
            $stock[$c]['kg'] += self::TYPES[$m['type']]['sign'] * (float) $m['q'];
        }
        ksort($stock);
        return $stock;
    }

    /** True when the month holding $date is already in stock_history for this commodity. */
    public static function monthClosed(PDO $pdo, string $commodity, string $date): bool
    {
        $st = $pdo->prepare('SELECT 1 FROM stock_history WHERE commodity = ? AND period = ?');
        $st->execute([$commodity, substr($date, 0, 7) . '-01']);
        return (bool) $st->fetchColumn();
    }

    /**
     * Validate and post one entry.
     * Anything that takes stock out holds the "nfa_stock" lock while it checks and posts, so two
     * windows and an encoder can never both spend the same last kilograms. The lock is re-entrant,
     * so a caller that already holds it (the Window release) can call this safely.
     *
     * @param array $in   type, commodity, date, quantity, sacks, party, reference, remarks, confirm_large
     * @param array $opts system => true when another module posts the entry (a window release):
     *                    allows types encoders cannot type, and skips the large-weight and
     *                    double-click checks, which exist to catch typing mistakes
     * @return array{ok:bool,errors:string[],needs_confirm:bool,id:int,txn_no:string,kg:float}
     */
    public static function record(PDO $pdo, array $in, string $by, int $largeKg, array $opts = []): array
    {
        $def    = self::TYPES[(string) ($in['type'] ?? '')] ?? null;
        $locked = false;
        if ($def && $def['sign'] < 0) {
            if (!(int) $pdo->query("SELECT GET_LOCK('nfa_stock', 5)")->fetchColumn()) {
                return ['ok' => false, 'errors' => ['The system is busy. Try again in a moment.'], 'needs_confirm' => false, 'id' => 0, 'txn_no' => '', 'kg' => 0.0];
            }
            $locked = true;
        }
        try {
            return self::post($pdo, $in, $by, $largeKg, $opts);
        } finally {
            if ($locked) {
                $pdo->query("SELECT RELEASE_LOCK('nfa_stock')");
            }
        }
    }

    private static function post(PDO $pdo, array $in, string $by, int $largeKg, array $opts): array
    {
        $system = !empty($opts['system']);
        $out = ['ok' => false, 'errors' => [], 'needs_confirm' => false, 'id' => 0, 'txn_no' => '', 'kg' => 0.0];
        $err = [];

        $type = (string) ($in['type'] ?? '');
        $def  = self::TYPES[$type] ?? null;
        if (!$def || (!$system && empty($def['entry']))) {
            $err[] = 'Choose what kind of entry this is.';
            $def = null;
        }

        $commodity = trim((string) ($in['commodity'] ?? ''));
        if (!in_array($commodity, self::commodities($pdo), true)) {
            $err[] = 'Choose the commodity.';
        }

        $date = trim((string) ($in['date'] ?? ''));
        $d = DateTime::createFromFormat('!Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) {
            $err[] = 'Enter a valid date.';
            $date = '';
        } elseif ($date > date('Y-m-d')) {
            $err[] = 'The date cannot be in the future.';
        } elseif ($date < date('Y-m-d', strtotime('-' . self::BACKDATE_DAYS . ' days'))) {
            $err[] = 'Entries can only be dated within the last ' . self::BACKDATE_DAYS . ' days. Ask Management to correct older records.';
        }

        $qtyText = str_replace([',', ' '], '', trim((string) ($in['quantity'] ?? '')));
        $qty = 0.0;
        if (!preg_match('/^\d+(\.\d{1,2})?$/', $qtyText) || (float) $qtyText <= 0) {
            $err[] = 'Enter the weight in kg (a number above 0).';
        } elseif ((float) $qtyText > self::MAX_KG) {
            $err[] = 'The weight cannot be more than ' . number_format(self::MAX_KG) . ' kg in one entry.';
        } else {
            $qty = (float) $qtyText;
        }

        $sacksText = trim((string) ($in['sacks'] ?? ''));
        $sacks = null;
        if ($sacksText !== '') {
            if (!ctype_digit($sacksText) || (int) $sacksText > 100000) {
                $err[] = 'Sacks must be a whole number.';
            } else {
                $sacks = (int) $sacksText;
            }
        }

        $party     = trim((string) ($in['party'] ?? ''));
        $reference = trim((string) ($in['reference'] ?? ''));
        $remarks   = trim((string) ($in['remarks'] ?? ''));
        if (mb_strlen($party) > 80) {
            $err[] = 'The name is longer than 80 characters.';
        }
        if (mb_strlen($reference) > 40) {
            $err[] = 'The reference number is longer than 40 characters.';
        }
        if (mb_strlen($remarks) > 255) {
            $err[] = 'The remarks are longer than 255 characters.';
        }

        if (!$err) {
            if (self::monthClosed($pdo, $commodity, $date)) {
                $err[] = date('F Y', strtotime($date)) . ' has already been closed for ' . $commodity . '. Ask Management to correct it in Historical Data.';
            }
        }

        if (!$err && $def['sign'] < 0) {
            $stock = self::stockOnHand($pdo);
            if (isset($stock[$commodity]) && $stock[$commodity]['since'] !== null && $qty > $stock[$commodity]['kg']) {
                $err[] = 'Only ' . number_format($stock[$commodity]['kg'], 0) . ' kg of ' . $commodity . ' is on hand, so ' . number_format($qty, 0) . ' kg cannot go out.';
            }
        }

        if (!$err && !$system && $largeKg > 0 && $qty > $largeKg && empty($in['confirm_large'])) {
            $out['needs_confirm'] = true;
            $err[] = 'This is a large entry (' . number_format($qty, 0) . ' kg). Check the weight, then tick the box to confirm.';
        }

        if (!$err && !$system) {
            $st = $pdo->prepare(
                "SELECT txn_no FROM inventory_transactions
                 WHERE created_by = ? AND type = ? AND commodity = ? AND quantity_kg = ? AND txn_date = ?
                   AND COALESCE(party, '') = ? AND status = 'posted' AND created_at >= NOW() - INTERVAL 2 MINUTE LIMIT 1"
            );
            $st->execute([$by, $type, $commodity, $qty, $date, $party]);
            if ($dup = $st->fetchColumn()) {
                $err[] = 'The same entry was just saved as ' . $dup . '. If it is really a second weighing, wait a moment and enter it again.';
            }
        }

        if ($err) {
            $out['errors'] = $err;
            return $out;
        }

        $own = !$pdo->inTransaction();   // a caller may already have a transaction open
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $pdo->prepare(
                "INSERT INTO inventory_transactions
                    (type, commodity, txn_date, quantity_kg, sacks, party, reference, remarks, "
                . ($system ? 'source, ' : '') . "status, created_by, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, " . ($system ? "'window', " : '') . "'posted', ?, NOW())"
            )->execute([
                $type, $commodity, $date, $qty, $sacks,
                $party !== '' ? $party : null,
                $reference !== '' ? $reference : null,
                $remarks !== '' ? $remarks : null,
                substr($by, 0, 30),
            ]);
            $id    = (int) $pdo->lastInsertId();
            $txnNo = $def['prefix'] . '-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT);
            $pdo->prepare('UPDATE inventory_transactions SET txn_no = ? WHERE id = ?')->execute([$txnNo, $id]);
            if ($own) {
                $pdo->commit();
            }
        } catch (Throwable $ex) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $ex;
        }

        return ['ok' => true, 'errors' => [], 'needs_confirm' => false, 'id' => $id, 'txn_no' => $txnNo, 'kg' => $qty];
    }

    /**
     * Void a posted entry. An encoder may void only their own entry made today;
     * $any lifts that limit (Management).
     * @return array{ok:bool,error:string,txn_no:string}
     */
    public static function void(PDO $pdo, int $id, string $reason, string $by, bool $any): array
    {
        $fail = function (string $m) {
            return ['ok' => false, 'error' => $m, 'txn_no' => ''];
        };

        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 255) {
            return $fail('Give a reason for voiding (5 to 255 characters).');
        }

        $st = $pdo->prepare('SELECT * FROM inventory_transactions WHERE id = ?');
        $st->execute([$id]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) {
            return $fail('That entry no longer exists.');
        }
        if ($t['status'] !== 'posted') {
            return $fail($t['txn_no'] . ' has already been voided.');
        }
        if (!$any && (strcasecmp($t['created_by'], $by) !== 0 || substr($t['created_at'], 0, 10) !== date('Y-m-d'))) {
            return $fail('You can only void your own entries from today. Ask Management to void ' . $t['txn_no'] . '.');
        }
        if (($t['source'] ?? 'entry') === 'window') {
            return $fail($t['txn_no'] . ' was posted by a release at the window and belongs to a reservation, so it cannot be voided here.');
        }
        if (self::monthClosed($pdo, $t['commodity'], $t['txn_date'])) {
            return $fail(date('F Y', strtotime($t['txn_date'])) . ' has been closed, so ' . $t['txn_no'] . ' cannot be voided. Correct it in Historical Data.');
        }

        // Voiding something that added stock must not leave a negative balance.
        if (self::TYPES[$t['type']]['sign'] > 0) {
            $stock = self::stockOnHand($pdo);
            $c = $t['commodity'];
            if (isset($stock[$c]) && $stock[$c]['since'] !== null && $stock[$c]['kg'] - (float) $t['quantity_kg'] < 0) {
                return $fail('Cannot void ' . $t['txn_no'] . ': that stock has already been sent out, so voiding it would leave ' . $c . ' below zero.');
            }
        }

        $pdo->prepare(
            "UPDATE inventory_transactions SET status = 'void', voided_by = ?, voided_at = NOW(), void_reason = ? WHERE id = ? AND status = 'posted'"
        )->execute([substr($by, 0, 30), $reason, $id]);

        return ['ok' => true, 'error' => '', 'txn_no' => $t['txn_no']];
    }

    /**
     * Close a completed month from the ledger into stock_history (source "system").
     * Month-end stock = previous month's recorded stock + movements; it stays
     * empty when the previous month has no recorded stock to start from.
     * @return array{ok:bool,error:string,rows:array}
     */
    public static function closeMonth(PDO $pdo, string $ym, string $by): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $ym) || $ym . '-01' > date('Y-m-01', strtotime('first day of last month'))) {
            return ['ok' => false, 'error' => 'Only completed months can be closed.', 'rows' => []];
        }
        $start = $ym . '-01';
        $end   = date('Y-m-d', strtotime($start . ' +1 month'));
        $prev  = date('Y-m-01', strtotime($start . ' -1 month'));

        $st = $pdo->prepare(
            "SELECT commodity, type, SUM(quantity_kg) AS q FROM inventory_transactions
             WHERE status = 'posted' AND txn_date >= ? AND txn_date < ? GROUP BY commodity, type"
        );
        $st->execute([$start, $end]);
        $sums = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $sums[$r['commodity']][$r['type']] = (float) $r['q'];
        }
        if (!$sums) {
            return ['ok' => false, 'error' => 'There are no inventory entries in ' . date('F Y', strtotime($start)) . '.', 'rows' => []];
        }

        $rows = [];
        $prevEnd = $pdo->prepare('SELECT ending_stock_kg FROM stock_history WHERE commodity = ? AND period = ?');
        foreach ($sums as $commodity => $t) {
            $in      = $t['receive_farmer'] ?? 0.0;
            $millIn  = $t['to_mill'] ?? 0.0;
            $millOut = $t['from_mill'] ?? 0.0;
            $out     = $t['release'] ?? 0.0;

            $prevEnd->execute([$commodity, $prev]);
            $p = $prevEnd->fetchColumn();
            $ending = null;
            if ($p !== false && $p !== null) {
                $ending = (float) $p + $in + $millOut - $out - $millIn;
                if ($ending < 0) {
                    return ['ok' => false, 'rows' => [], 'error' => $commodity . ' would end ' . date('F Y', strtotime($start))
                        . ' below zero (' . number_format($ending, 0) . ' kg). Check the entries for that month before closing it.'];
                }
            }
            $rows[] = ['commodity' => $commodity, 'incoming' => $in, 'outgoing' => $out, 'mill_in' => $millIn, 'mill_out' => $millOut, 'ending' => $ending];
        }

        $pdo->beginTransaction();
        try {
            $up = $pdo->prepare(
                "INSERT INTO stock_history
                    (commodity, period, incoming_kg, outgoing_kg, milling_in_kg, milling_out_kg, ending_stock_kg, source, updated_by, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'system', ?, NOW())
                 ON DUPLICATE KEY UPDATE incoming_kg = VALUES(incoming_kg), outgoing_kg = VALUES(outgoing_kg),
                                         milling_in_kg = VALUES(milling_in_kg), milling_out_kg = VALUES(milling_out_kg),
                                         ending_stock_kg = VALUES(ending_stock_kg), source = 'system',
                                         updated_by = VALUES(updated_by), updated_at = NOW()"
            );
            foreach ($rows as $r) {
                $up->execute([$r['commodity'], $start, $r['incoming'], $r['outgoing'], $r['mill_in'], $r['mill_out'], $r['ending'], substr($by, 0, 30)]);
            }
            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $ex;
        }
        return ['ok' => true, 'error' => '', 'rows' => $rows];
    }
}