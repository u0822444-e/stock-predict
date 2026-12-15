<?php
/**
 * views/pages/forecast.php – forecasting and analytics for Management
 *
 * Reads monthly history from stock_history, forecasts incoming and outgoing
 * stock with ForecastService, and turns that into a stock projection, a
 * safety-level warning and a suggested purchase plan. The page also tests the
 * method on the most recent year so managers can see how far off it has been.
 */
require_once __DIR__ . '/../../app/helpers/helpers.php';
require_once __DIR__ . '/../../app/services/ForecastService.php';
require_permission('forecast.view');

$pdo         = db();
$pageTitle   = 'Forecasting';
$currentPage = 'forecast';
$pageScripts = ['chart.umd.min.js', 'forecast.js'];

if (!function_exists('fc_kg')) {
    function fc_kg($value): string
    {
        return number_format(round((float) $value), 0) . ' kg';
    }
    function fc_month(string $ym): string
    {
        return date('M Y', strtotime($ym . '-01'));
    }
    function fc_tons($kg): float
    {
        return round($kg / 1000, 1);
    }
    function fc_pct(float $v, int $decimals = 1): string
    {
        return ($v > 0 ? '+' : '') . number_format($v, $decimals) . '%';
    }
}

$horizon       = min(24, max(3, (int) setting($pdo, 'forecast_horizon_months', '12')));
$historyMonths = min(120, max(24, (int) setting($pdo, 'history_months', '60')));
$minCover      = min(12, max(1, (int) setting($pdo, 'min_cover_months', '2')));
$highPct       = min(50, max(5, (int) setting($pdo, 'high_demand_pct', '10')));
$leadMonths    = min(6, max(0, (int) setting($pdo, 'lead_time_months', '1')));

$loadError   = false;
$commodities = [];
$commodity   = '';
$outNoun = 'demand';   // what the stock going out is called for this commodity (set below)
$outDesc = 'released to consumers';
$fi = $fo = $bi = $bo = $proj = null;
$si = $so = null;
$baseStock = null;
$baseMonth = '';
$stockNote = '';
$stockHist = [];

if ($pdo) {
    try {
        $counts      = $pdo->query('SELECT commodity, COUNT(*) AS n FROM stock_history GROUP BY commodity ORDER BY commodity')->fetchAll(PDO::FETCH_KEY_PAIR);
        $commodities = array_keys($counts);
        $mostData    = $counts ? array_keys($counts, max($counts))[0] : '';   // open on the commodity with the longest history
        $wanted      = trim((string) ($_GET['commodity'] ?? ''));
        $commodity   = in_array($wanted, $commodities, true) ? $wanted : $mostData;

        if ($commodity !== '') {
            $st = $pdo->prepare(
                'SELECT DATE_FORMAT(period, "%Y-%m") AS ym, incoming_kg, outgoing_kg, milling_in_kg, milling_out_kg, ending_stock_kg
                 FROM stock_history WHERE commodity = ? ORDER BY period'
            );
            $st->execute([$commodity]);
            $all = $st->fetchAll(PDO::FETCH_ASSOC);

            // keep the most recent $historyMonths months
            $lastYm  = $all ? $all[count($all) - 1]['ym'] : null;
            $cutoff  = $lastYm ? ForecastService::addMonths($lastYm, -($historyMonths - 1)) : null;
            // Stock coming in = from farmers + milled output received; going out = to consumers + sent to the mill.
            $inBy = $outBy = $endBy = [];
            $sumConsumers = $sumMill = 0.0;
            foreach ($all as $r) {
                if ($r['ym'] < $cutoff) {
                    continue;
                }
                $inBy[$r['ym']]  = (float) $r['incoming_kg'] + (float) $r['milling_out_kg'];
                $outBy[$r['ym']] = (float) $r['outgoing_kg'] + (float) $r['milling_in_kg'];
                $endBy[$r['ym']] = $r['ending_stock_kg'] === null ? null : (float) $r['ending_stock_kg'];
                $sumConsumers   += (float) $r['outgoing_kg'];
                $sumMill        += (float) $r['milling_in_kg'];
            }
            if ($sumMill > 0 && $sumConsumers > 0) {
                [$outNoun, $outDesc] = ['outflow', 'released to consumers and sent to the mill'];
            } elseif ($sumMill > 0) {
                [$outNoun, $outDesc] = ['milling', 'sent to the mill'];
            }

            $si = ForecastService::fillGaps($inBy);
            $so = ForecastService::fillGaps($outBy);

            if ($si && $so) {
                $fi = ForecastService::forecast($si['values'], $si['start'], $horizon);
                $fo = ForecastService::forecast($so['values'], $so['start'], $horizon);
                $bi = ForecastService::backtest($si['values'], $si['start']);
                $bo = ForecastService::backtest($so['values'], $so['start']);

                // stock at the end of each month: the recorded figure, else last month plus in minus out
                $prev = null;
                $derived = false;
                foreach ($si['values'] as $i => $inVal) {
                    $ym = ForecastService::addMonths($si['start'], $i);
                    if (isset($endBy[$ym])) {
                        $prev = $endBy[$ym];
                        $derived = false;
                    } elseif ($prev !== null) {
                        $prev += $inVal - $so['values'][$i];
                        $derived = true;
                    }
                    $stockHist[$ym] = $prev;
                }
                $baseMonth = $si['end'];
                $baseStock = $stockHist[$baseMonth] ?? null;
                if ($baseStock !== null && $derived) {
                    $stockNote = 'Ending stock was not recorded for the latest month, so it is calculated from the last recorded figure.';
                }
                if ($fi && $fo && $baseStock !== null) {
                    $proj = ForecastService::project($baseStock, $fi['points'], $fo['points'], $minCover);
                }
            }
        }
    } catch (Throwable $ex) {
        error_log('[forecast] ' . $ex->getMessage());
        $loadError = true;
    }
}

/* ---------- figures for the page ---------- */

$fcReady   = $fi && $fo;
$seasonal  = $fcReady && $fo['seasonal'];
$monthsOn  = $so ? count($so['values']) : 0;

$cautiousBelow = null;
$next3Demand   = null;
$cover         = null;
$demandTotal   = null;
if ($proj) {
    foreach ($proj['rows'] as $r) {
        if ($r['cautious'] < $r['safety']) {
            $cautiousBelow = $r['month'];
            break;
        }
    }
}
if ($fo) {
    $demandTotal = array_sum(array_column($fo['points'], 'value'));
    $next3Demand = array_sum(array_column(array_slice($fo['points'], 0, 3), 'value')) / min(3, count($fo['points']));
    if ($baseStock !== null && $next3Demand > 0) {
        $cover = $baseStock / $next3Demand;
    }
}

/* ---------- preparation calendar ---------- */

$prep = $fo ? ForecastService::preparation(
    $fo['points'],
    $proj ? $proj['rows'] : null,
    $seasonal ? $fo['indices'] : null,
    (float) $highPct,
    $leadMonths,
    date('Y-m')
) : [];
$prepAttention = array_values(array_filter($prep, function ($p) {
    return $p['level'] !== 'ok';
}));
$flagInfo = [
    'stockout' => ['st-bad',  'Stock-out'],
    'low'      => ['st-warn', 'Low stock'],
    'watch'    => ['st-warn', 'Close call'],
    'high'     => ['st-info', 'High ' . $outNoun],
];
$monthList = function (array $rows): string {
    return implode(', ', array_map(function ($p) {
        return fc_month($p['month']);
    }, $rows));
};

/* ---------- chart data (metric tons) ---------- */

$chart = null;
if ($fcReady) {
    $showHist = min($monthsOn, 24);
    $histStart = $monthsOn - $showHist;

    $labels = $actual = $forecast = $low = $high = [];
    for ($i = $histStart; $i < $monthsOn; $i++) {
        $labels[] = fc_month(ForecastService::addMonths($so['start'], $i));
        $actual[] = fc_tons($so['values'][$i]);
        $forecast[] = $low[] = $high[] = null;
    }
    // join the lines: the forecast starts from the last real month
    $lastIdx = count($actual) - 1;
    $forecast[$lastIdx] = $low[$lastIdx] = $high[$lastIdx] = $actual[$lastIdx];
    foreach ($fo['points'] as $p) {
        $labels[]   = fc_month($p['month']);
        $actual[]   = null;
        $forecast[] = fc_tons($p['value']);
        $low[]      = fc_tons($p['low']);
        $high[]     = fc_tons($p['high']);
    }

    $stockChart = null;
    if ($proj) {
        $sLabels = $sActual = $sCentral = $sCautious = $sSafety = [];
        $showS = min($monthsOn, 24);
        for ($i = $monthsOn - $showS; $i < $monthsOn; $i++) {
            $ym = ForecastService::addMonths($so['start'], $i);
            $sLabels[]   = fc_month($ym);
            $sActual[]   = isset($stockHist[$ym]) ? fc_tons($stockHist[$ym]) : null;
            $sCentral[]  = $sCautious[] = $sSafety[] = null;
        }
        $li = count($sActual) - 1;
        $sCentral[$li] = $sCautious[$li] = $sActual[$li];
        foreach ($proj['rows'] as $r) {
            $sLabels[]   = fc_month($r['month']);
            $sActual[]   = null;
            $sCentral[]  = fc_tons($r['stock']);
            $sCautious[] = fc_tons($r['cautious']);
            $sSafety[]   = fc_tons($r['safety']);
        }
        $stockChart = ['labels' => $sLabels, 'actual' => $sActual, 'central' => $sCentral, 'cautious' => $sCautious, 'safety' => $sSafety];
    }

    $chart = [
        'demand' => ['labels' => $labels, 'actual' => $actual, 'forecast' => $forecast, 'low' => $low, 'high' => $high],
        'stock'  => $stockChart,
        'cover'  => $minCover,
        'noun'   => $outNoun,
        'prep'   => $proj ? [
            'labels' => array_map(function ($p) {
                return fc_month($p['month']);
            }, $prep),
            'cover'  => array_map(function ($p) {
                return $p['cover'] === null ? 0 : round($p['cover'], 1);
            }, $prep),
            'levels' => array_column($prep, 'level'),
            'notes'  => array_map(function ($p) use ($flagInfo) {
                return implode(' + ', array_map(function ($f) use ($flagInfo) {
                    return $flagInfo[$f][1];
                }, $p['flags']));
            }, $prep),
        ] : null,
    ];
}
$footerInline = $chart ? 'window.FORECAST = ' . json_encode($chart, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';' : '';

$monthNames = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

require __DIR__ . '/../components/header.php';

render_page_head(
    'Forecasting',
    $monthsOn
        ? '<span class="d-none d-sm-inline">Based on ' . (int) $monthsOn . ' months, ' . e(fc_month($so['start'])) . ' to ' . e(fc_month($so['end'])) . '</span>'
        : ''
);
render_flash();

if (!$pdo || $loadError) {
    echo '<div class="alert alert-danger py-2" role="alert">The forecast could not be loaded. Check that MySQL is running and that '
        . 'schema-forecasting.sql has been run in the stock_db database.</div>';
    require __DIR__ . '/../components/footer.php';
    return;
}

if (!$commodities):
?>
    <section class="card" style="max-width: 40rem;">
        <div class="card-header"><h2 class="card-heading">No history to forecast from yet</h2></div>
        <div class="card-body">
            <p>The forecast learns from past monthly records of stock received and released. Load them first.</p>
            <a class="btn btn-primary btn-sm" href="<?= e(page_url('history')) ?>">Go to Historical Data</a>
        </div>
    </section>
<?php
    require __DIR__ . '/../components/footer.php';
    return;
endif;
?>

    <?php if (count($commodities) > 1): ?>
        <form method="get" action="<?= e(app_base()) ?>/index.php" class="filter-bar mb-3 d-flex align-items-end gap-2">
            <input type="hidden" name="page" value="forecast">
            <div>
                <label class="form-label" for="f-commodity">Commodity</label>
                <select id="f-commodity" name="commodity" class="form-select form-select-sm">
                    <?php foreach ($commodities as $c): ?>
                        <option value="<?= e($c) ?>"<?= $c === $commodity ? ' selected' : '' ?>><?= e($c) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-sm btn-primary">Show</button>
        </form>
    <?php endif; ?>

    <?php if (!$fcReady): ?>
        <div class="alert alert-warning py-2" role="alert">
            <strong>Not enough history yet.</strong>
            <?= (int) $monthsOn ?> month<?= $monthsOn === 1 ? '' : 's' ?> of <?= e($commodity) ?> on file; at least <?= ForecastService::MIN_ANY ?> are needed for any forecast,
            and 24 or more to detect seasonal patterns.
            <a class="alert-link" href="<?= e(page_url('history')) ?>">Add history</a>
        </div>
<?php require __DIR__ . '/../components/footer.php'; return; endif; ?>

    <?php if ($proj && $proj['first_stockout']): ?>
        <div class="alert alert-danger py-2 mb-2" role="alert">
            <strong>Stock is projected to run out in <?= e(fc_month($proj['first_stockout'])) ?>.</strong>
            About <?= e(fc_kg($proj['total_receipts'])) ?> more would need to arrive over the next <?= (int) $horizon ?> months to stay at the <?= (int) $minCover ?>-month safety level.
        </div>
    <?php elseif ($proj && $proj['first_below']): ?>
        <div class="alert alert-warning py-2 mb-2" role="alert">
            <strong>Stock is projected to fall below the <?= (int) $minCover ?>-month safety level in <?= e(fc_month($proj['first_below'])) ?>.</strong>
            About <?= e(fc_kg($proj['total_receipts'])) ?> more would need to arrive over the next <?= (int) $horizon ?> months to stay above it.
        </div>
    <?php elseif ($proj): ?>
        <div class="alert alert-success py-2 mb-2" role="status">
            Stock is projected to stay above the <?= (int) $minCover ?>-month safety level for the next <?= (int) $horizon ?> months.
        </div>
    <?php endif; ?>
    <?php if (!$proj): ?>
        <div class="alert alert-info py-2 mb-2" role="note">
            No ending stock is on file for <?= e($commodity) ?>, so only the incoming and <?= e($outNoun) ?> forecast is shown.
            Add ending stock figures in <a class="alert-link" href="<?= e(page_url('history')) ?>">Historical Data</a> to see the stock projection and purchase guidance.
        </div>
    <?php endif; ?>
    <?php if (!$seasonal): ?>
        <div class="alert alert-info py-2 mb-2" role="note">
            <?= e($fo['label']) ?>. Seasonal patterns are not reflected yet.
        </div>
    <?php endif; ?>
    <?php if ($so['filled'] > 0): ?>
        <div class="alert alert-secondary py-2 mb-2" role="note">
            <?= (int) $so['filled'] ?> month<?= $so['filled'] > 1 ? 's are' : ' is' ?> missing from the history and was filled by averaging the months around it.
            <a href="<?= e(page_url('history', ['commodity' => $commodity])) ?>">Review the data</a>
        </div>
    <?php endif; ?>
    <?php if ($stockNote): ?>
        <div class="alert alert-secondary py-2 mb-2" role="note"><?= e($stockNote) ?></div>
    <?php endif; ?>

    <div class="row g-3 mt-0 mb-3">
        <div class="col-lg-4">
            <section class="card h-100" aria-labelledby="key-h">
                <div class="card-header"><h2 id="key-h" class="card-heading">Key figures: <?= e($commodity) ?></h2></div>
                <table class="table table-sm status-table mb-0">
                    <tbody>
                    <?php if ($baseStock !== null): ?>
                        <tr>
                            <th scope="row">Stock at end of <?= e(fc_month($baseMonth)) ?></th>
                            <td><?= e(fc_kg($baseStock)) ?></td>
                        </tr>
                    <?php endif; ?>
                    <tr>
                        <th scope="row">Expected <?= e($outNoun) ?>, next <?= (int) $horizon ?> months</th>
                        <td><?= e(fc_kg($demandTotal)) ?>
                            <div class="text-muted"><?= e(fc_kg($demandTotal / $horizon)) ?> a month on average</div></td>
                    </tr>
                    <?php if ($cover !== null): ?>
                        <tr>
                            <th scope="row">Months of cover now</th>
                            <td><?= e(number_format($cover, 1)) ?> months
                                <div class="text-muted">at the expected <?= e($outNoun) ?> for the next 3 months</div></td>
                        </tr>
                    <?php endif; ?>
                    <?php if ($proj): ?>
                        <tr>
                            <th scope="row">Below <?= (int) $minCover ?>-month safety level</th>
                            <td>
                                <?php if ($proj['first_below']): ?>
                                    <span class="st st-warn"><?= e(fc_month($proj['first_below'])) ?></span>
                                <?php else: ?>
                                    <span class="st st-ok">Not within <?= (int) $horizon ?> months</span>
                                <?php endif; ?>
                                <?php if ($cautiousBelow && $cautiousBelow !== $proj['first_below']): ?>
                                    <div class="text-muted">If <?= e($outNoun) ?> runs high every month: <?= e(fc_month($cautiousBelow)) ?></div>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Suggested receipts</th>
                            <td><?= $proj['total_receipts'] > 0 ? e(fc_kg($proj['total_receipts'])) : '<span class="st st-ok">None needed</span>' ?>
                                <?php if ($proj['total_receipts'] > 0): ?>
                                    <div class="text-muted"><?= e(number_format($proj['total_receipts'] / ForecastService::BAG_KG)) ?> bags of <?= (int) ForecastService::BAG_KG ?> kg</div>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endif; ?>
                    <tr>
                        <th scope="row"><?= e(ucfirst($outNoun)) ?> forecast accuracy</th>
                        <td>
                            <?php if ($bo): ?>
                                Off by <?= e(number_format($bo['mape'], 1)) ?>% on average
                                <div class="text-muted">over the last <?= (int) $bo['months'] ?> months, tested without peeking</div>
                            <?php else: ?>
                                <span class="text-muted">Needs 36 months of history to test</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    </tbody>
                </table>
            </section>
        </div>

        <div class="col-lg-8">
            <section class="card h-100" aria-labelledby="dem-h">
                <div class="card-header"><h2 id="dem-h" class="card-heading">Monthly <?= e($outNoun) ?>: stock <?= e($outDesc) ?></h2></div>
                <div class="card-body">
                    <div class="chart-box">
                        <canvas id="demandChart" role="img"
                                aria-label="Line chart of monthly stock going out, past and forecast, with an 80 percent range"></canvas>
                    </div>
                </div>
            </section>
        </div>
    </div>

    <section class="card mb-3" aria-labelledby="prep-h">
        <div class="card-header"><h2 id="prep-h" class="card-heading">Months to prepare for</h2></div>
        <div class="card-body pb-2">
            <?php
            $stockouts = array_filter($prep, function ($p) { return in_array('stockout', $p['flags'], true); });
            $buys      = array_filter($prep, function ($p) { return $p['receipt'] > 0; });
            $highs     = array_filter($prep, function ($p) { return in_array('high', $p['flags'], true); });
            $closes    = array_filter($prep, function ($p) { return in_array('watch', $p['flags'], true); });
            ?>
            <?php if (!$prepAttention): ?>
                <p class="mb-2"><span class="st st-ok">Nothing to prepare for.</span>
                    No month in the next <?= (int) $horizon ?> months is expected to run low<?= $seasonal ? ' or to have unusually high ' . e($outNoun) : '' ?>.</p>
            <?php else: ?>
                <ul class="mb-2 ps-3">
                    <?php if ($stockouts): ?>
                        <li><span class="st st-bad">Stock is projected to run out:</span> <?= e($monthList($stockouts)) ?>.</li>
                    <?php endif; ?>
                    <?php if ($buys): ?>
                        <li><span class="st st-warn">Stock needs to arrive for:</span> <?= e($monthList($buys)) ?>.</li>
                    <?php endif; ?>
                    <?php if ($highs): ?>
                        <li><span class="st st-info">Seasonally high <?= e($outNoun) ?>:</span> <?= e($monthList($highs)) ?>.</li>
                    <?php endif; ?>
                    <?php if ($closes): ?>
                        <li><span class="st st-warn">Close calls:</span> <?= e($monthList($closes)) ?>.</li>
                    <?php endif; ?>
                </ul>
            <?php endif; ?>
            <?php if (!$seasonal): ?>
                <p class="text-muted small mb-2">Seasonally high months cannot be flagged until there are 24 months of history.</p>
            <?php endif; ?>

            <?php if ($proj): ?>
                <div class="chart-box" style="height: 230px;">
                    <canvas id="prepChart" role="img"
                            aria-label="Bar chart of projected months of stock cover for each upcoming month, coloured by how much preparation the month needs"></canvas>
                </div>
                <div class="legend-row" aria-hidden="true">
                    <span><i class="swatch sw-stockout"></i>Stock-out</span>
                    <span><i class="swatch sw-low"></i>Low stock</span>
                    <span><i class="swatch sw-watch"></i>Close call</span>
                    <span><i class="swatch sw-high"></i>High <?= e($outNoun) ?></span>
                    <span><i class="swatch sw-ok"></i>OK</span>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($prepAttention): ?>
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead>
                <tr>
                    <th>Month</th>
                    <th>Why</th>
                    <?php if ($proj): ?><th class="text-end">Stock cover</th><?php endif; ?>
                    <th class="text-end">Expected <?= e($outNoun) ?> (kg)</th>
                    <?php if ($seasonal): ?><th class="text-end">vs average month</th><?php endif; ?>
                    <th>What to prepare</th>
                    <th>Start by</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($prepAttention as $p): ?>
                    <tr>
                        <td class="text-nowrap"><?= e(fc_month($p['month'])) ?></td>
                        <td>
                            <?php foreach ($p['flags'] as $flag): ?>
                                <span class="st <?= e($flagInfo[$flag][0]) ?> d-block"><?= e($flagInfo[$flag][1]) ?></span>
                            <?php endforeach; ?>
                        </td>
                        <?php if ($proj): ?>
                            <td class="text-end"><?= $p['cover'] === null ? '' : e(number_format($p['cover'], 1)) . ' mo' ?></td>
                        <?php endif; ?>
                        <td class="text-end"><?= e(number_format(round($p['outflow']))) ?></td>
                        <?php if ($seasonal): ?>
                            <td class="text-end"><?= $p['index_pct'] === null ? '' : e(fc_pct($p['index_pct'], 0)) ?></td>
                        <?php endif; ?>
                        <td>
                            <?php if ($p['receipt'] > 0): ?>
                                <div>Arrange about <strong><?= e(number_format($p['receipt'])) ?> kg</strong>
                                    (<?= e(number_format($p['receipt'] / ForecastService::BAG_KG)) ?> bags) to arrive by <?= e(fc_month($p['month'])) ?>.</div>
                            <?php elseif ($p['covered_by']): ?>
                                <div class="text-muted">Covered by the purchase planned for <?= e(fc_month($p['covered_by'])) ?>.</div>
                            <?php endif; ?>
                            <?php if (in_array('watch', $p['flags'], true)): ?>
                                <div>Enough as expected, but one high month could leave stock about <?= e(number_format($p['buffer'])) ?> kg under the safety level. Consider a buffer of that size.</div>
                            <?php endif; ?>
                            <?php if (in_array('high', $p['flags'], true)): ?>
                                <div>Usually runs <?= e(fc_pct((float) $p['index_pct'], 0)) ?> above an average month. Keep about <?= e(number_format(round($p['outflow']))) ?> kg available.</div>
                            <?php endif; ?>
                        </td>
                        <td class="text-nowrap">
                            <?php if ($p['covered_by'] && $p['receipt'] <= 0 && !in_array('high', $p['flags'], true)): ?>
                                <span class="text-muted">See above</span>
                            <?php elseif ($p['overdue']): ?>
                                <span class="st st-bad">Now</span>
                                <div class="text-muted small">lead time already started</div>
                            <?php else: ?>
                                <?= e(fc_month($p['prepare_by'])) ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <div class="card-footer text-muted small">
            A month is <strong>low stock</strong> when projected stock would last under <?= (int) $minCover ?> months,
            <strong>high <?= e($outNoun) ?></strong> when it usually runs at least <?= (int) $highPct ?>% above an average month, and a
            <strong>close call</strong> when one month at the top of its range would push stock under the safety level.
            Start dates assume purchasing needs <?= (int) $leadMonths ?> month<?= $leadMonths === 1 ? '' : 's' ?> of lead time.
            <?php if (can('settings.business')): ?>These can be changed in <a href="<?= e(page_url('settings')) ?>">Settings</a>.<?php endif; ?>
        </div>
    </section>

    <?php if ($proj): ?>
    <div class="row g-3 mb-3">
        <div class="col-lg-8">
            <section class="card h-100" aria-labelledby="stk-h">
                <div class="card-header"><h2 id="stk-h" class="card-heading">Projected stock on hand</h2></div>
                <div class="card-body">
                    <div class="chart-box">
                        <canvas id="stockChart" role="img"
                                aria-label="Line chart of stock on hand, past and projected, with the safety level"></canvas>
                    </div>
                </div>
            </section>
        </div>
        <div class="col-lg-4">
            <section class="card h-100" aria-labelledby="sea-h">
                <div class="card-header"><h2 id="sea-h" class="card-heading">Seasonal pattern</h2></div>
                <?php if ($seasonal): ?>
                    <table class="table table-sm mb-0">
                        <thead><tr><th>Month</th><th class="text-end"><?= e(ucfirst($outNoun)) ?></th><th class="text-end">Incoming</th></tr></thead>
                        <tbody>
                        <?php foreach ($monthNames as $m => $name):
                            $d = ($fo['indices'][$m] - 1) * 100;
                            $s = $fi['seasonal'] ? ($fi['indices'][$m] - 1) * 100 : null; ?>
                            <tr>
                                <td><?= e($name) ?></td>
                                <td class="text-end<?= $d >= 5 ? ' st-warn' : '' ?>"><?= e(fc_pct($d, 0)) ?></td>
                                <td class="text-end"><?= $s === null ? '' : e(fc_pct($s, 0)) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <div class="card-footer text-muted small">
                        How far each month usually sits above or below an average month. Highlighted: <?= e($outNoun) ?> at least 5% above average.
                    </div>
                <?php else: ?>
                    <div class="card-body text-muted">Needs 24 months of history to detect a seasonal pattern.</div>
                <?php endif; ?>
            </section>
        </div>
    </div>
    <?php endif; ?>

    <section class="card mb-3" aria-labelledby="plan-h">
        <div class="card-header"><h2 id="plan-h" class="card-heading">Month-by-month outlook</h2></div>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead>
                <tr>
                    <th>Month</th>
                    <th class="text-end">Expected incoming (kg)</th>
                    <th class="text-end">Expected <?= e($outNoun) ?> (kg)</th>
                    <th class="text-end"><?= e(ucfirst($outNoun)) ?> range (kg)</th>
                    <?php if ($proj): ?>
                        <th class="text-end">Projected stock (kg)</th>
                        <th class="text-end">Safety level (kg)</th>
                        <th>Status</th>
                        <th class="text-end">Suggested receipt (kg)</th>
                    <?php endif; ?>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($fo['points'] as $i => $p):
                    $r = $proj ? $proj['rows'][$i] : null; ?>
                    <tr>
                        <td class="text-nowrap"><?= e(fc_month($p['month'])) ?></td>
                        <td class="text-end"><?= e(number_format(round($fi['points'][$i]['value']))) ?></td>
                        <td class="text-end"><?= e(number_format(round($p['value']))) ?></td>
                        <td class="text-end text-muted"><?= e(number_format(round($p['low']))) ?> to <?= e(number_format(round($p['high']))) ?></td>
                        <?php if ($r): ?>
                            <td class="text-end"><?= e(number_format(round($r['stock']))) ?></td>
                            <td class="text-end text-muted"><?= e(number_format(round($r['safety']))) ?></td>
                            <td>
                                <?php if ($r['status'] === 'stockout'): ?><span class="st st-bad">Stock-out</span>
                                <?php elseif ($r['status'] === 'below'): ?><span class="st st-warn">Below safety level</span>
                                <?php else: ?><span class="st st-ok">OK</span><?php endif; ?>
                            </td>
                            <td class="text-end"><?= $r['receipt'] > 0 ? e(number_format($r['receipt'])) : '<span class="text-muted">None</span>' ?></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="card-footer text-muted small">
            Projected stock = last stock on hand plus expected incoming minus expected <?= e($outNoun) ?>. Incoming is stock from farmers plus milled output received; <?= e($outNoun) ?> is stock <?= e($outDesc) ?>. Suggested receipts are the extra stock that would have to arrive that month
            to keep at least <?= (int) $minCover ?> months of <?= e($outNoun) ?> on hand, rounded up to whole <?= (int) ForecastService::BAG_KG ?> kg bags. They are guidance for planning, not an order.
        </div>
    </section>

    <section class="card mb-3" aria-labelledby="acc-h">
        <div class="card-header"><h2 id="acc-h" class="card-heading">How accurate has this been?</h2></div>
        <?php if ($bo): ?>
            <div class="card-body pb-2">
                <p class="mb-2">
                    To check the method, the most recent <?= (int) $bo['months'] ?> months were hidden from it and forecast from the history before them.
                    For <?= e($outNoun) ?>, the forecast was off by <strong><?= e(number_format($bo['mape'], 1)) ?>%</strong> on average
                    (simply repeating the same month a year earlier would have been off by <?= e(number_format($bo['naive_mape'], 1)) ?>%).
                    The actual figure landed inside the stated range in <strong><?= (int) $bo['inside'] ?> of <?= (int) $bo['months'] ?></strong> months, and the forecast ran
                    <?= $bo['bias'] > 0 ? 'high' : 'low' ?> by <?= e(number_format(abs($bo['bias']), 1)) ?>% on average.
                    <?php if ($bi): ?>
                        For incoming stock the average miss was <?= e(number_format($bi['mape'], 1)) ?>%.
                    <?php endif; ?>
                </p>
                <?php if ($bo['naive_mape'] < $bo['mape']): ?>
                    <p class="mb-2 st-warn"><strong>The method did not beat "same as last year" on this data.</strong> Treat the numbers with extra caution.</p>
                <?php endif; ?>
            </div>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead>
                    <tr>
                        <th>Month</th>
                        <th class="text-end">Actual <?= e($outNoun) ?> (kg)</th>
                        <th class="text-end">Forecast (kg)</th>
                        <th class="text-end">Difference</th>
                        <th>In range</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($bo['rows'] as $r):
                        $diff = $r['actual'] > 0 ? ($r['forecast'] - $r['actual']) / $r['actual'] * 100 : 0;
                        $in = $r['actual'] >= $r['low'] && $r['actual'] <= $r['high']; ?>
                        <tr>
                            <td><?= e(fc_month($r['month'])) ?></td>
                            <td class="text-end"><?= e(number_format(round($r['actual']))) ?></td>
                            <td class="text-end"><?= e(number_format(round($r['forecast']))) ?></td>
                            <td class="text-end"><?= e(fc_pct($diff)) ?></td>
                            <td><?= $in ? '<span class="st st-ok">Yes</span>' : '<span class="text-muted">No</span>' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <div class="card-body text-muted">
                Accuracy can be tested once there are 36 months of history (<?= (int) $monthsOn ?> on file). The test hides the latest 12 months, forecasts them, and compares.
            </div>
        <?php endif; ?>
    </section>

    <details class="card mb-3">
        <summary class="card-header card-heading" style="cursor: pointer;">How this forecast works and what it cannot know</summary>
        <div class="card-body">
            <p><strong>Method.</strong> It measures how much each calendar month usually sits above or below an average month (the seasonal pattern),
                fits a straight-line trend to the history once seasons are removed, and combines the two. The range shows where about 8 of 10 months are expected to fall; it widens the further ahead the forecast looks.</p>
            <p><strong>What it cannot know.</strong> Calamities, policy changes, price changes, new programs, or a change in how stock is recorded are not in past records,
                so the forecast will not anticipate them. Use it as a starting point for purchasing, pricing and rationing decisions, and adjust it with what you know.</p>
            <p class="mb-0"><strong>Making it better.</strong> More years of complete monthly records, accurate ending stock figures, and correcting any months that were recorded wrongly all improve results.
                Settings holds the forecast horizon, how much history is used, and the safety stock level.</p>
        </div>
    </details>

<?php require __DIR__ . '/../components/footer.php'; ?>