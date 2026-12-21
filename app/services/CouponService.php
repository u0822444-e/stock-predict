<?php
/**
 * app/services/CouponService.php
 * The coupon register: generating batches, looking coupons up, voiding, listing.
 *
 * Number format:  PREFIX-000123-K7M2
 *   PREFIX  set by the administrator in Settings ("coupon_prefix"); new batches use whatever it is
 *           at the moment they are generated, coupons already printed keep theirs
 *   000123  running number per prefix, continuing from batch to batch
 *   K7M2    random check code from letters and digits that cannot be confused when read (no O, 0, I, 1)
 *
 * Because of the check code, knowing one coupon does not let anyone work out the next: a made-up
 * number is almost certain not to be in the register. A coupon's use (reserved, released) is read
 * from the reservations table, so there is only one place that says what happened to it.
 */
class CouponService
{
    const MAX_BATCH      = 2000;                                   // coupons in one batch
    const MAX_SEQ        = 999999;                                 // six digits per prefix
    const ALPHABET       = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    const CHECK_LEN      = 4;
    const PREFIX_PATTERN = '/^[A-Z][A-Z0-9]{1,7}$/';               // 2 to 8 capitals or digits, starting with a letter
    const DEFAULT_PREFIX = 'NFA';

    /** The prefix new batches will use. */
    public static function prefix(?PDO $pdo): string
    {
        $p = strtoupper(trim(setting($pdo, 'coupon_prefix', self::DEFAULT_PREFIX)));
        return preg_match(self::PREFIX_PATTERN, $p) ? $p : self::DEFAULT_PREFIX;
    }

    /** Letters and digits only, capitals: how coupons are matched however they were typed. */
    public static function key(string $couponNo): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper($couponNo));
    }

    public static function format(string $prefix, int $seq, string $check): string
    {
        return $prefix . '-' . str_pad((string) $seq, 6, '0', STR_PAD_LEFT) . '-' . $check;
    }

    /** True once the register holds at least one coupon (and the table exists). */
    public static function registryActive(PDO $pdo): bool
    {
        try {
            return (bool) $pdo->query('SELECT 1 FROM coupons LIMIT 1')->fetchColumn();
        } catch (Throwable $ex) {
            return false;
        }
    }

    public static function lookup(PDO $pdo, string $key): ?array
    {
        $st = $pdo->prepare('SELECT * FROM coupons WHERE coupon_key = ?');
        $st->execute([$key]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Generate a batch.
     * @return array{ok:bool,error:string,batch_id?:int,prefix?:string,first?:int,last?:int,quantity?:int}
     */
    public static function generate(PDO $pdo, int $quantity, string $label, string $by): array
    {
        $fail = function (string $m) {
            return ['ok' => false, 'error' => $m];
        };
        if ($quantity < 1 || $quantity > self::MAX_BATCH) {
            return $fail('Choose a quantity from 1 to ' . number_format(self::MAX_BATCH) . '.');
        }
        $label = trim($label);
        if (mb_strlen($label) > 80) {
            return $fail('The label is longer than 80 characters.');
        }
        $prefix = strtoupper(trim(setting($pdo, 'coupon_prefix', self::DEFAULT_PREFIX)));
        if (!preg_match(self::PREFIX_PATTERN, $prefix)) {
            return $fail('The coupon prefix in Settings is not valid. Ask the administrator to set it (2 to 8 capital letters or digits).');
        }

        if (!(int) $pdo->query("SELECT GET_LOCK('nfa_coupons', 10)")->fetchColumn()) {
            return $fail('The system is busy. Try again in a moment.');
        }
        try {
            $pdo->beginTransaction();
            try {
                $st = $pdo->prepare('SELECT last_seq FROM coupon_counters WHERE prefix = ? FOR UPDATE');
                $st->execute([$prefix]);
                $last = $st->fetchColumn();
                if ($last === false) {
                    $pdo->prepare('INSERT INTO coupon_counters (prefix, last_seq) VALUES (?, 0)')->execute([$prefix]);
                    $last = 0;
                }
                $first = (int) $last + 1;
                $end   = (int) $last + $quantity;
                if ($end > self::MAX_SEQ) {
                    $pdo->rollBack();
                    return $fail('The prefix ' . $prefix . ' only has ' . number_format(max(0, self::MAX_SEQ - (int) $last)) . ' numbers left. Ask the administrator to use a new prefix.');
                }
                $pdo->prepare('UPDATE coupon_counters SET last_seq = ? WHERE prefix = ?')->execute([$end, $prefix]);

                $pdo->prepare(
                    'INSERT INTO coupon_batches (prefix, first_seq, last_seq, quantity, label, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())'
                )->execute([$prefix, $first, $end, $quantity, $label !== '' ? $label : null, substr($by, 0, 30)]);
                $batchId = (int) $pdo->lastInsertId();

                $max = strlen(self::ALPHABET) - 1;
                for ($from = $first; $from <= $end; $from += 500) {
                    $to = min($end, $from + 499);
                    $rows = [];
                    $args = [];
                    for ($seq = $from; $seq <= $to; $seq++) {
                        $check = '';
                        for ($i = 0; $i < self::CHECK_LEN; $i++) {
                            $check .= self::ALPHABET[random_int(0, $max)];
                        }
                        $no = self::format($prefix, $seq, $check);
                        $rows[] = '(?, ?, ?, ?, NOW())';
                        array_push($args, $batchId, $seq, $no, self::key($no));
                    }
                    $pdo->prepare('INSERT INTO coupons (batch_id, seq, coupon_no, coupon_key, created_at) VALUES ' . implode(',', $rows))->execute($args);
                }
                $pdo->commit();
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('[coupons] ' . $ex->getMessage());
                return $fail('The batch could not be generated, so nothing was created. If this keeps happening, check that schema-coupons.sql has been run.');
            }
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('nfa_coupons')");
        }

        return ['ok' => true, 'error' => '', 'batch_id' => $batchId, 'prefix' => $prefix, 'first' => $first, 'last' => $end, 'quantity' => $quantity];
    }

    public static function batch(PDO $pdo, int $id): ?array
    {
        $st = $pdo->prepare('SELECT * FROM coupon_batches WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Newest batches with how many of their coupons are reserved, released or voided. */
    public static function batches(PDO $pdo, int $limit = 50): array
    {
        return $pdo->query(
            "SELECT b.*, COALESCE(u.reserved, 0) AS reserved, COALESCE(u.released, 0) AS released, COALESCE(v.voided, 0) AS voided
             FROM coupon_batches b
             LEFT JOIN (
                 SELECT c.batch_id, COUNT(DISTINCT c.id) AS reserved,
                        COUNT(DISTINCT CASE WHEN r.status = 'released' THEN c.id END) AS released
                 FROM coupons c JOIN reservations r ON r.coupon_key = c.coupon_key AND r.status IN ('queued','serving','released')
                 GROUP BY c.batch_id
             ) u ON u.batch_id = b.id
             LEFT JOIN (SELECT batch_id, COUNT(*) AS voided FROM coupons WHERE status = 'void' GROUP BY batch_id) v ON v.batch_id = b.id
             ORDER BY b.id DESC LIMIT " . (int) $limit
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** One page of a batch's coupons, each with what became of it. */
    public static function coupons(PDO $pdo, int $batchId, int $offset, int $limit, string $filter = ''): array
    {
        $where = 'c.batch_id = ?';
        if ($filter === 'void') {
            $where .= " AND c.status = 'void'";
        }
        $use = "(SELECT CONCAT(r.status, '|', r.queue_no, '|', r.queue_date) FROM reservations r
                 WHERE r.coupon_key = c.coupon_key AND r.status IN ('queued','serving','released') ORDER BY r.id DESC LIMIT 1)";
        if ($filter === 'unused') {
            $where .= " AND c.status = 'issued' AND $use IS NULL";
        } elseif ($filter === 'used') {
            $where .= " AND $use IS NOT NULL";
        }
        $st = $pdo->prepare("SELECT COUNT(*) FROM coupons c WHERE $where");
        $st->execute([$batchId]);
        $total = (int) $st->fetchColumn();

        $st = $pdo->prepare("SELECT c.*, $use AS used FROM coupons c WHERE $where ORDER BY c.seq LIMIT :lim OFFSET :off");
        $st->bindValue(1, $batchId, PDO::PARAM_INT);
        $st->bindValue(':lim', $limit, PDO::PARAM_INT);
        $st->bindValue(':off', $offset, PDO::PARAM_INT);
        $st->execute();
        return ['total' => $total, 'rows' => $st->fetchAll(PDO::FETCH_ASSOC)];
    }

    /** Coupons of a batch by running number, for printing: every one, or only a range. */
    public static function forPrint(PDO $pdo, int $batchId, ?int $fromSeq, ?int $toSeq): array
    {
        $sql  = "SELECT coupon_no, seq FROM coupons WHERE batch_id = ? AND status = 'issued'";
        $args = [$batchId];
        if ($fromSeq !== null) {
            $sql .= ' AND seq >= ?';
            $args[] = $fromSeq;
        }
        if ($toSeq !== null) {
            $sql .= ' AND seq <= ?';
            $args[] = $toSeq;
        }
        $st = $pdo->prepare($sql . ' ORDER BY seq');
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Coupon numbers in a running-number range of a batch, for a batch reservation. */
    public static function range(PDO $pdo, int $batchId, int $fromSeq, int $toSeq): array
    {
        $st = $pdo->prepare("SELECT coupon_no FROM coupons WHERE batch_id = ? AND status = 'issued' AND seq BETWEEN ? AND ? ORDER BY seq LIMIT 1001");
        $st->execute([$batchId, $fromSeq, $toSeq]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function markPrinted(PDO $pdo, int $batchId, string $by): void
    {
        $pdo->prepare('UPDATE coupon_batches SET print_count = print_count + 1, last_printed_at = NOW(), last_printed_by = ? WHERE id = ?')
            ->execute([substr($by, 0, 30), $batchId]);
    }

    /**
     * Cancel a coupon that was lost or misprinted. A coupon that already has a reservation cannot
     * be voided: cancel the reservation first.
     * @return array{ok:bool,error:string,coupon_no?:string}
     */
    public static function void(PDO $pdo, int $id, string $reason, string $by): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 255) {
            return ['ok' => false, 'error' => 'Give a reason for voiding (3 to 255 characters).'];
        }
        $st = $pdo->prepare('SELECT * FROM coupons WHERE id = ?');
        $st->execute([$id]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) {
            return ['ok' => false, 'error' => 'That coupon no longer exists.'];
        }
        if ($c['status'] === 'void') {
            return ['ok' => false, 'error' => $c['coupon_no'] . ' is already void.'];
        }
        $st = $pdo->prepare("SELECT queue_no FROM reservations WHERE coupon_key = ? AND status IN ('queued','serving','released') LIMIT 1");
        $st->execute([$c['coupon_key']]);
        if ($q = $st->fetchColumn()) {
            return ['ok' => false, 'error' => $c['coupon_no'] . ' already has reservation ' . $q . ' and cannot be voided.'];
        }
        $pdo->prepare("UPDATE coupons SET status = 'void', void_reason = ?, voided_by = ?, voided_at = NOW() WHERE id = ? AND status = 'issued'")
            ->execute([$reason, substr($by, 0, 30), $id]);
        return ['ok' => true, 'error' => '', 'coupon_no' => $c['coupon_no']];
    }
}