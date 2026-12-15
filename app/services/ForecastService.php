<?php
/**
 * app/services/ForecastService.php
 * Monthly stock forecasting that managers can read and check.
 *
 * Method (classical decomposition):
 *   1. Seasonal pattern: how much each calendar month usually sits above or
 *      below the yearly average, measured against a centred 12-month average.
 *   2. Trend: a straight line fitted to the de-seasonalised history.
 *   3. Forecast = trend x seasonal pattern.
 *   4. Range: the 80% range comes from how far past months missed their fit,
 *      widened because a model always fits its own history better than the future.
 *
 * With 6 to 23 months of history there is not enough to see seasons, so the
 * average of the last 6 months is used. With fewer than 6 there is no forecast.
 * With 36 or more months, the model is also tested against the most recent
 * 12 months it was not allowed to see (backtest).
 *
 * Series are plain arrays of floats, oldest first, one value per month, with
 * $start as the 'Y-m' of the first value.
 */
class ForecastService
{
    const MIN_SEASONAL   = 24;   // months needed to see seasons
    const MIN_ANY        = 6;    // months needed for any forecast
    const MIN_BACKTEST   = 36;   // months needed to test against a held-out year
    const Z_80           = 1.2816;
    /* Misses on the data the model was fitted to understate how far off it is on
       months it has not seen. Tested on rolling 12-month holdouts, widening the
       range by this factor makes the stated 80% range hold about 80% of the time. */
    const SIGMA_INFLATION = 1.4;
    const BAG_KG         = 50;   // purchases are planned in whole 50 kg bags

    /** 'Y-m' plus or minus whole months. */
    public static function addMonths(string $ym, int $k): string
    {
        $d = DateTime::createFromFormat('!Y-m', $ym);
        $d->modify(($k >= 0 ? '+' : '') . $k . ' month');
        return $d->format('Y-m');
    }

    /** Whole months from $a to $b (b later = positive). */
    public static function monthsBetween(string $a, string $b): int
    {
        $da = DateTime::createFromFormat('!Y-m', $a);
        $db = DateTime::createFromFormat('!Y-m', $b);
        return ((int) $db->format('Y') - (int) $da->format('Y')) * 12 + ((int) $db->format('n') - (int) $da->format('n'));
    }

    /**
     * Turn month => value pairs into a gap-free series. Missing months are
     * filled by straight-line interpolation.
     * @param array<string,float> $byMonth keyed 'Y-m'
     * @return array{values:float[],start:string,end:string,filled:int}|null
     */
    public static function fillGaps(array $byMonth): ?array
    {
        if (!$byMonth) {
            return null;
        }
        ksort($byMonth);
        $keys  = array_keys($byMonth);
        $start = $keys[0];
        $end   = $keys[count($keys) - 1];
        $span  = self::monthsBetween($start, $end) + 1;

        $values = [];
        $filled = 0;
        for ($i = 0; $i < $span; $i++) {
            $values[$i] = $byMonth[self::addMonths($start, $i)] ?? null;
        }
        for ($i = 0; $i < $span; $i++) {
            if ($values[$i] !== null) {
                continue;
            }
            $prev = $i - 1;
            while ($prev >= 0 && $values[$prev] === null) {
                $prev--;
            }
            $next = $i + 1;
            while ($next < $span && $values[$next] === null) {
                $next++;
            }
            // first and last months always exist, so both neighbours do
            $values[$i] = $values[$prev] + ($values[$next] - $values[$prev]) * (($i - $prev) / ($next - $prev));
            $filled++;
        }
        return ['values' => array_map('floatval', $values), 'start' => $start, 'end' => $end, 'filled' => $filled];
    }

    /**
     * Forecast the next $horizon months.
     * @return array|null null when there is not enough history
     */
    public static function forecast(array $values, string $start, int $horizon): ?array
    {
        $n = count($values);
        if ($n < self::MIN_ANY || $horizon < 1) {
            return null;
        }

        $last   = self::addMonths($start, $n - 1);
        $points = [];

        if ($n < self::MIN_SEASONAL) {
            $tail = array_slice($values, -self::MIN_ANY);
            $mean = array_sum($tail) / count($tail);
            $sd   = self::stdDev($tail);
            for ($h = 1; $h <= $horizon; $h++) {
                $points[] = [
                    'month' => self::addMonths($last, $h),
                    'value' => $mean,
                    'low'   => max(0.0, $mean - self::Z_80 * $sd),
                    'high'  => $mean + self::Z_80 * $sd,
                ];
            }
            return [
                'method'   => 'average',
                'label'    => 'Average of the last 6 months (at least 24 months of history are needed to detect seasons)',
                'seasonal' => false,
                'indices'  => null,
                'sigma'    => $sd,
                'points'   => $points,
            ];
        }

        $startNum = (int) substr($start, 5, 2);   // calendar month of the first value, 1 to 12
        $idx      = self::seasonalIndices($values, $startNum);

        // trend on de-seasonalised values: d = a + b * t
        $d = [];
        foreach ($values as $t => $y) {
            $d[$t] = $y / $idx[(($startNum - 1 + $t) % 12)];
        }
        [$a, $b] = self::linearFit($d);

        $sse = 0.0;
        foreach ($values as $t => $y) {
            $fit  = ($a + $b * $t) * $idx[(($startNum - 1 + $t) % 12)];
            $sse += ($y - $fit) ** 2;
        }
        $sigma = sqrt($sse / max(1, $n - 2)) * self::SIGMA_INFLATION;

        for ($h = 1; $h <= $horizon; $h++) {
            $t     = $n - 1 + $h;
            $value = max(0.0, ($a + $b * $t) * $idx[(($startNum - 1 + $t) % 12)]);
            $width = self::Z_80 * $sigma * sqrt(1 + $h / $n);   // wider the further ahead
            $points[] = [
                'month' => self::addMonths($last, $h),
                'value' => $value,
                'low'   => max(0.0, $value - $width),
                'high'  => $value + $width,
            ];
        }

        return [
            'method'   => 'seasonal',
            'label'    => 'Seasonal pattern and trend from ' . $n . ' months of history',
            'seasonal' => true,
            'indices'  => $idx,   // index 0 = January
            'sigma'    => $sigma,
            'points'   => $points,
        ];
    }

    /**
     * Test the method on the most recent 12 months by hiding them from it.
     * @return array|null null when there are fewer than 36 months
     */
    public static function backtest(array $values, string $start, int $holdout = 12): ?array
    {
        $n = count($values);
        if ($n < self::MIN_BACKTEST) {
            return null;
        }
        $train = array_slice($values, 0, $n - $holdout);
        $fc    = self::forecast($train, $start, $holdout);
        if (!$fc || !$fc['seasonal']) {
            return null;
        }

        $rows = [];
        $apeSum = $naiveSum = $biasSum = 0.0;
        $counted = $inside = 0;
        foreach ($fc['points'] as $i => $p) {
            $actual = $values[$n - $holdout + $i];
            $naive  = $values[$n - $holdout + $i - 12];   // simply repeat the same month last year
            $rows[] = [
                'month'    => $p['month'],
                'actual'   => $actual,
                'forecast' => $p['value'],
                'low'      => $p['low'],
                'high'     => $p['high'],
            ];
            if ($actual > 0) {
                $apeSum   += abs($actual - $p['value']) / $actual;
                $naiveSum += abs($actual - $naive) / $actual;
                $biasSum  += ($p['value'] - $actual) / $actual;
                $counted++;
            }
            if ($actual >= $p['low'] && $actual <= $p['high']) {
                $inside++;
            }
        }
        if (!$counted) {
            return null;
        }
        return [
            'rows'       => $rows,
            'mape'       => $apeSum / $counted * 100,       // average % miss
            'naive_mape' => $naiveSum / $counted * 100,     // average % miss of "same as last year"
            'bias'       => $biasSum / $counted * 100,      // + means forecast ran high
            'inside'     => $inside,                        // months that landed inside the 80% range
            'months'     => count($rows),
        ];
    }

    /**
     * Stock month by month from forecast supply and demand, plus a purchase
     * plan that keeps stock at or above the safety level.
     *
     * @param array $in  forecast incoming points (as returned by forecast())
     * @param array $out forecast outgoing points
     * @return array{rows:array,first_below:?string,first_stockout:?string,total_receipts:float}
     */
    public static function project(float $startStock, array $in, array $out, float $minCoverMonths): array
    {
        $rows = [];
        $central = $cautious = $planned = $startStock;
        $firstBelow = $firstStockout = null;
        $totalReceipts = 0.0;

        foreach ($out as $i => $o) {
            $inValue = $in[$i]['value'];
            $month   = $o['month'];

            $central  += $inValue - $o['value'];
            $cautious += $inValue - $o['high'];   // demand at the top of its range
            $safety    = $minCoverMonths * $o['value'];

            $status = 'ok';
            if ($central < 0) {
                $status = 'stockout';
            } elseif ($central < $safety) {
                $status = 'below';
            }
            if ($status !== 'ok' && $firstBelow === null) {
                $firstBelow = $month;
            }
            if ($status === 'stockout' && $firstStockout === null) {
                $firstStockout = $month;
            }

            // Planned stock: what would have to arrive to stay at the safety level.
            $planned += $inValue - $o['value'];
            $receipt = 0.0;
            if ($planned < $safety) {
                $receipt  = ceil(($safety - $planned) / self::BAG_KG) * self::BAG_KG;
                $planned += $receipt;
            }
            $totalReceipts += $receipt;

            $rows[] = [
                'month'    => $month,
                'incoming' => $inValue,
                'outgoing' => $o['value'],
                'out_low'  => $o['low'],
                'out_high' => $o['high'],
                'stock'    => $central,
                'cautious' => $cautious,
                'safety'   => $safety,
                'status'   => $status,
                'receipt'  => $receipt,
            ];
        }

        return [
            'rows'           => $rows,
            'first_below'    => $firstBelow,
            'first_stockout' => $firstStockout,
            'total_receipts' => $totalReceipts,
        ];
    }

    /**
     * Turn the forecast into a preparation calendar: which upcoming months need
     * attention, why, and when to start getting ready.
     *
     * A month is flagged when
     *   stockout - projected stock runs out
     *   low      - projected stock is under the safety level
     *   watch    - stock is enough as expected but would fall short if that one
     *              month's outflow came in at the top of its range
     *   high     - outflow is seasonally high: the month usually runs at least
     *              $highPct percent above an average month
     * "level" is the most serious flag, in the order above.
     *
     * @param array      $outPoints  forecast outflow points
     * @param array|null $projRows   rows from project(), or null when there is no starting stock
     * @param array|null $outIndices seasonal indices for outflow (0 = January), or null
     * @return array[] one entry per forecast month
     */
    public static function preparation(array $outPoints, ?array $projRows, ?array $outIndices, float $highPct, int $leadMonths, string $currentYm): array
    {
        $result      = [];
        $lastReceipt = null;   // month of the most recent suggested purchase
        foreach ($outPoints as $i => $o) {
            $month    = $o['month'];
            $calIdx   = (int) substr($month, 5, 2) - 1;
            $indexPct = $outIndices ? ($outIndices[$calIdx] - 1) * 100 : null;
            $row      = $projRows[$i] ?? null;

            $flags  = [];
            $level  = 'ok';
            $buffer = 0.0;
            if ($row) {
                if ($row['status'] === 'stockout') {
                    $flags[] = 'stockout';
                    $level   = 'stockout';
                } elseif ($row['status'] === 'below') {
                    $flags[] = 'low';
                    $level   = 'low';
                } else {
                    // a close call: one high month would push stock under the safety level
                    $gap = $row['safety'] - ($row['stock'] - ($row['out_high'] - $row['outgoing']));
                    if ($gap > 0) {
                        $flags[] = 'watch';
                        $level   = 'watch';
                        $buffer  = ceil($gap / self::BAG_KG) * self::BAG_KG;
                    }
                }
            }
            if ($indexPct !== null && $indexPct >= $highPct) {
                $flags[] = 'high';
                if ($level === 'ok') {
                    $level = 'high';
                }
            }

            if ($row && $row['receipt'] > 0) {
                $lastReceipt = $month;
            }
            // low months with no purchase of their own are covered by an earlier one
            $coveredBy = ($row && in_array($level, ['low', 'stockout'], true) && $row['receipt'] <= 0) ? $lastReceipt : null;

            $prepareBy = self::addMonths($month, -max(0, $leadMonths));
            $result[] = [
                'month'      => $month,
                'level'      => $level,
                'flags'      => $flags,
                'index_pct'  => $indexPct,
                'outflow'    => $o['value'],
                'cover'      => ($row && $o['value'] > 0) ? $row['stock'] / $o['value'] : null,
                'receipt'    => $row ? $row['receipt'] : 0.0,
                'buffer'     => $buffer,
                'covered_by' => $coveredBy,
                'prepare_by' => $prepareBy,
                'overdue'    => $prepareBy < $currentYm,   // the lead time has already started
            ];
        }
        return $result;
    }

    /* ---------- internals ---------- */

    /**
     * Seasonal index for each calendar month (0 = January). 1.0 is an average
     * month; 1.10 means 10% above average.
     */
    private static function seasonalIndices(array $values, int $startMonthNum): array
    {
        $n   = count($values);
        $sum = array_fill(0, 12, 0.0);
        $cnt = array_fill(0, 12, 0);

        // centred 12-month moving average (2x12), defined for t = 6 .. n-7
        for ($t = 6; $t <= $n - 7; $t++) {
            $cma = 0.5 * $values[$t - 6] + 0.5 * $values[$t + 6];
            for ($k = -5; $k <= 5; $k++) {
                $cma += $values[$t + $k];
            }
            $cma /= 12;
            if ($cma <= 0) {
                continue;
            }
            $m = ($startMonthNum - 1 + $t) % 12;
            $sum[$m] += $values[$t] / $cma;
            $cnt[$m]++;
        }

        $idx = [];
        for ($m = 0; $m < 12; $m++) {
            $idx[$m] = $cnt[$m] ? $sum[$m] / $cnt[$m] : 1.0;
        }
        $mean = array_sum($idx) / 12;
        foreach ($idx as $m => $v) {
            $idx[$m] = max(0.1, $v / $mean);   // average month = 1.0; never so small it blows up a division
        }
        return $idx;
    }

    /** Least-squares line y = a + b*t for t = 0..n-1. */
    private static function linearFit(array $y): array
    {
        $n = count($y);
        $meanT = ($n - 1) / 2;
        $meanY = array_sum($y) / $n;
        $num = $den = 0.0;
        foreach ($y as $t => $v) {
            $num += ($t - $meanT) * ($v - $meanY);
            $den += ($t - $meanT) ** 2;
        }
        $b = $den > 0 ? $num / $den : 0.0;
        return [$meanY - $b * $meanT, $b];
    }

    private static function stdDev(array $v): float
    {
        $n = count($v);
        if ($n < 2) {
            return 0.0;
        }
        $mean = array_sum($v) / $n;
        $ss = 0.0;
        foreach ($v as $x) {
            $ss += ($x - $mean) ** 2;
        }
        return sqrt($ss / ($n - 1));
    }
}