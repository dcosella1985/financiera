<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/contabilidad.php';
$emp = requireEmpresa();
$pdo = db();
asegurarSchemaIngresosEgresos();

$periodo = $_GET['periodo'] ?? date('Y-m');
$t = totalesPeriodo((int)$emp['id'], $periodo);

// Saldo total en bancos
$bancos = $pdo->prepare('SELECT id FROM bancos WHERE empresa_id = ? AND activo = 1');
$bancos->execute([$emp['id']]);
$saldoBancos = 0;
foreach ($bancos->fetchAll() as $b) { $saldoBancos += saldoBanco((int)$b['id']); }

// Conteos
$cAsientos = $pdo->prepare('SELECT COUNT(*) FROM asientos WHERE empresa_id = ?');
$cAsientos->execute([$emp['id']]); $nAsientos = (int)$cAsientos->fetchColumn();
$cCuentas = $pdo->prepare('SELECT COUNT(*) FROM cuentas WHERE empresa_id = ?');
$cCuentas->execute([$emp['id']]); $nCuentas = (int)$cCuentas->fetchColumn();

// Periodo anterior para comparación
$periodoAnterior = date('Y-m', strtotime($periodo . '-01 -1 month'));
$desdePeriodo = $periodo . '-01';
$hastaPeriodo = date('Y-m-t', strtotime($desdePeriodo));
$desdeAnterior = date('Y-m-01', strtotime($periodo . '-01 -1 month'));
$hastaAnterior = date('Y-m-t', strtotime($desdeAnterior));

$prevIE = $pdo->prepare("SELECT
    COALESCE(SUM(CASE WHEN tipo='ingreso' THEN monto ELSE 0 END),0) ingresos,
    COALESCE(SUM(CASE WHEN tipo='egreso' THEN monto ELSE 0 END),0) egresos
    FROM ingresos_egresos WHERE empresa_id = ? AND fecha BETWEEN ? AND ?");
$prevIE->execute([$emp['id'], $desdeAnterior, $hastaAnterior]);
$prevTotales = $prevIE->fetch();

// *** INGRESOS Y EGRESOS ***
$totIE = $pdo->prepare("SELECT
    COALESCE(SUM(CASE WHEN tipo='ingreso' THEN monto ELSE 0 END),0) total_ingresos,
    COALESCE(SUM(CASE WHEN tipo='egreso' THEN monto ELSE 0 END),0) total_egresos,
    COUNT(*) total_docs,
    COALESCE(SUM(CASE WHEN tipo='ingreso' THEN 1 ELSE 0 END),0) docs_ingresos,
    COALESCE(SUM(CASE WHEN tipo='egreso' THEN 1 ELSE 0 END),0) docs_egresos
    FROM ingresos_egresos WHERE empresa_id=? AND fecha BETWEEN ? AND ?");
$totIE->execute([$emp['id'], $desdePeriodo, $hastaPeriodo]);
$totalesIE = $totIE->fetch();

// Últimos ingresos/egresos
$ultIE = $pdo->prepare('SELECT * FROM ingresos_egresos WHERE empresa_id=? ORDER BY fecha DESC, id DESC LIMIT 6');
$ultIE->execute([$emp['id']]);
$ultimosIE = $ultIE->fetchAll();

// Últimos asientos
$ult = $pdo->prepare('SELECT * FROM asientos WHERE empresa_id = ? ORDER BY fecha DESC, numero DESC LIMIT 6');
$ult->execute([$emp['id']]);
$ultimos = $ult->fetchAll();

$trend = $pdo->prepare("SELECT fecha,
    COALESCE(SUM(CASE WHEN tipo='ingreso' THEN monto ELSE 0 END),0) ingresos,
    COALESCE(SUM(CASE WHEN tipo='egreso' THEN monto ELSE 0 END),0) egresos
    FROM ingresos_egresos
    WHERE empresa_id = ? AND fecha BETWEEN ? AND ?
    GROUP BY fecha ORDER BY fecha");
$trend->execute([$emp['id'], $desdePeriodo, $hastaPeriodo]);
$trendData = $trend->fetchAll();
$maxTrend = 1;
$trendLabels = [];
$trendIncome = [];
$trendExpense = [];
$trendNeto = [];
$minNeto = 0;
$maxNeto = 0;
foreach ($trendData as $row) {
    $ing = (float)$row['ingresos'];
    $eg = (float)$row['egresos'];
    $net = $ing - $eg;
    $trendLabels[] = substr($row['fecha'], 8, 2);
    $trendIncome[] = $ing;
    $trendExpense[] = $eg;
    $trendNeto[] = $net;
    $maxTrend = max($maxTrend, $ing, $eg);
    $minNeto = min($minNeto, $net);
    $maxNeto = max($maxNeto, $net);
}
$netRange = max(1, max(abs($minNeto), abs($maxNeto)));
$topCats = $pdo->prepare("SELECT tipo, categoria, COALESCE(SUM(monto),0) total
    FROM ingresos_egresos
    WHERE empresa_id = ? AND fecha BETWEEN ? AND ?
    GROUP BY tipo,categoria
    ORDER BY total DESC LIMIT 5");
$topCats->execute([$emp['id'], $desdePeriodo, $hastaPeriodo]);
$topCategories = $topCats->fetchAll();

$ingresosCrecimiento = null;
if ((float)$prevTotales['ingresos'] > 0) {
    $ingresosCrecimiento = (($totalesIE['total_ingresos'] - (float)$prevTotales['ingresos']) / max(1, (float)$prevTotales['ingresos'])) * 100;
}
$egresosCrecimiento = null;
if ((float)$prevTotales['egresos'] > 0) {
    $egresosCrecimiento = (($totalesIE['total_egresos'] - (float)$prevTotales['egresos']) / max(1, (float)$prevTotales['egresos'])) * 100;
}
$netoPeriodo = (float)$totalesIE['total_ingresos'] - (float)$totalesIE['total_egresos'];
$rentabilidad = (float)$totalesIE['total_ingresos'] > 0 ? $netoPeriodo / (float)$totalesIE['total_ingresos'] * 100 : 0;
$gastoRatio = (float)$totalesIE['total_ingresos'] > 0 ? (float)$totalesIE['total_egresos'] / (float)$totalesIE['total_ingresos'] * 100 : 0;
$recomendacion = 'Revisar los movimientos para mantener control y apoyar la toma de decisiones.';
if ($netoPeriodo < 0) {
    $recomendacion = 'Atención: los gastos superan los ingresos. Reducir costos o aumentar ventas.';
} elseif ($t['iva_pagar'] > 0 && $netoPeriodo >= 0) {
    $recomendacion = 'Tienes IVA a pagar. Asegúrate de reservar efectivo y preparar tu declaración.';
} elseif ($netoPeriodo > 0 && $gastoRatio < 70) {
    $recomendacion = 'Buen momento: los ingresos superan los gastos y la liquidez es sólida.';
}

$pageTitle = 'Panel principal';
require_once __DIR__ . '/../includes/app_header.php';
?>
<div class="dashboard-page">
  <div class="dashboard-hero">
    <div class="hero-content">
      <div>
        <p class="eyebrow">Resumen financiero</p>
        <h1>Panel principal</h1>
        <p class="dashboard-subtitle">Panel ejecutivo con los indicadores clave de desempeño financiero, movimientos de IVA y la salud del flujo de caja para tomar decisiones rápidas y efectivas.</p>
      </div>
      <div class="dashboard-header-actions">
        <form method="get" class="hero-filter">
          <input class="input" type="month" name="periodo" value="<?= e($periodo) ?>" onchange="this.form.submit()">
        </form>
        <a class="btn btn-sm btn-accent" href="<?= BASE_URL ?>/app/ingresos_egresos.php">Registrar movimiento</a>
        <a class="btn btn-sm btn-ghost" href="<?= BASE_URL ?>/app/f29.php?periodo=<?= e($periodo) ?>">Ir al F29</a>
      </div>
    </div>
    <div class="hero-widgets">
      <div class="hero-widget gradient-primary">
        <div class="widget-label">Ventas del período</div>
        <strong><?= clp($t['ventas']['total']) ?></strong>
        <small><?= (int)$t['ventas']['docs'] ?> documentos</small>
      </div>
      <div class="hero-widget gradient-accent">
        <div class="widget-label">Ingresos</div>
        <strong><?= clp($totalesIE['total_ingresos']) ?></strong>
        <small><?= (int)$totalesIE['docs_ingresos'] ?> movimientos</small>
      </div>
      <div class="hero-widget gradient-danger">
        <div class="widget-label">Egresos</div>
        <strong><?= clp($totalesIE['total_egresos']) ?></strong>
        <small><?= (int)$totalesIE['docs_egresos'] ?> movimientos</small>
      </div>
      <div class="hero-widget gradient-graph">
        <div class="widget-label">IVA a pagar</div>
        <strong><?= clp($t['iva_pagar']) ?></strong>
        <small><?= periodoLegible($periodo) ?></small>
      </div>
    </div>
  </div>

  <div class="grid-2 dashboard-main-row" style="margin-bottom:1.5rem">
  <div class="card chart-card chart-panel">
    <div class="card-header">
      <div>
        <h3>Ingreso neto diario</h3>
        <p class="meta">Evolución del saldo neto generado por los ingresos y egresos en el período seleccionado.</p>
      </div>
      <span class="badge badge-blue">Período <?= e($periodo) ?></span>
    </div>
    <?php if ($trendData): ?>
      <?php
        $chartPoints = [];
        $count = count($trendNeto);
        $step = $count > 1 ? 80 / ($count - 1) : 0;
        foreach ($trendNeto as $index => $value) {
            $x = 10 + ($step * $index);
            $y = 90 - (($value + $netRange) / ($netRange * 2) * 80);
            $chartPoints[] = sprintf('%.2f,%.2f', $x, $y);
        }
        $chartPath = implode(' L ', $chartPoints);
        $chartAreaPath = 'M10,90 L' . $chartPath . ' L90,90 Z';
      ?>
      <div class="chart-figure">
        <svg viewBox="0 0 100 100" class="chart-line-svg" aria-label="Tendencia neta">
          <defs>
            <linearGradient id="heroGradient" x1="0" y1="0" x2="0" y2="1">
              <stop offset="0%" stop-color="rgba(59,130,246,.85)" />
              <stop offset="100%" stop-color="rgba(59,130,246,0)" />
            </linearGradient>
          </defs>
          <path d="M10,90 L90,90" stroke="var(--border)" stroke-width=".5" />
          <path d="M10,10 L10,90" stroke="var(--border)" stroke-width=".5" />
          <path d="M<?= $chartPath ?>" class="chart-line-path" />
          <path d="<?= $chartAreaPath ?>" fill="url(#heroGradient)" opacity=".6" />
          <?php foreach ($chartPoints as $point): ?>
            <?php list($px, $py) = explode(',', $point); ?>
            <circle cx="<?= $px ?>" cy="<?= $py ?>" r="1.8" fill="var(--primary)" />
          <?php endforeach; ?>
        </svg>
      </div>
    <?php else: ?>
      <p class="muted">No hay registros de ingresos y egresos en este período.</p>
    <?php endif; ?>
  </div>

  <div class="dashboard-card-row">
    <div class="dashboard-summary-card">
      <div class="card-header"><h3>Estado financiero</h3></div>
      <div class="metric-row"><span>Saldo bancos</span><strong><?= clp($saldoBancos) ?></strong></div>
      <div class="metric-row"><span>Rentabilidad</span><strong><?= $totalesIE['total_ingresos'] > 0 ? number_format($rentabilidad,1). '%' : '—' ?></strong></div>
      <div class="metric-row"><span>Documentos</span><strong><?= (int)$totalesIE['total_docs'] ?></strong></div>
      <div class="metric-row"><span>Flujo de caja</span><strong><?= $saldoBancos >= 0 ? 'Positivo' : 'Negativo' ?></strong></div>
    </div>
    <div class="dashboard-summary-card">
      <div class="card-header"><h3>Perspectiva de IVA</h3></div>
      <div class="metric-row"><span>IVA Débito</span><strong><?= clp($t['iva_debito']) ?></strong></div>
      <div class="metric-row"><span>IVA Crédito</span><strong><?= clp($t['iva_credito']) ?></strong></div>
      <div class="metric-row"><span>IVA a pagar</span><strong><?= clp($t['iva_pagar']) ?></strong></div>
      <div class="metric-row"><span>Remanente</span><strong><?= clp($t['remanente']) ?></strong></div>
    </div>
    <div class="dashboard-summary-card">
      <div class="card-header"><h3>Recomendación</h3></div>
      <p class="muted"><?= e($recomendacion) ?></p>
      <div class="dashboard-actions">
        <a class="btn btn-sm btn-accent" href="<?= BASE_URL ?>/app/ingresos_egresos.php">Registrar movimiento</a>
        <a class="btn btn-sm btn-ghost" href="<?= BASE_URL ?>/app/f29.php?periodo=<?= e($periodo) ?>">Declarar F29</a>
      </div>
    </div>
  </div>
</div>

<div class="grid-4 dashboard-stats" style="margin-bottom:1.5rem">
  <div class="kpi-mini">
    <div class="icon">💵</div>
    <div class="info">
      <div class="label">Ventas del período</div>
      <div class="value"><?= clp($t['ventas']['total']) ?></div>
      <div class="trend"><?= (int)$t['ventas']['docs'] ?> documentos</div>
    </div>
  </div>
  <div class="kpi-mini">
    <div class="icon">📈</div>
    <div class="info">
      <div class="label">Ingresos</div>
      <div class="value"><?= clp($totalesIE['total_ingresos']) ?></div>
      <div class="trend"><?= $ingresosCrecimiento === null ? 'Nuevo período' : number_format($ingresosCrecimiento,1).'%' ?> vs prev.</div>
    </div>
  </div>
  <div class="kpi-mini">
    <div class="icon">📉</div>
    <div class="info">
      <div class="label">Egresos</div>
      <div class="value"><?= clp($totalesIE['total_egresos']) ?></div>
      <div class="trend"><?= $egresosCrecimiento === null ? 'Sin comparación' : number_format($egresosCrecimiento,1).'%' ?></div>
    </div>
  </div>
  <div class="kpi-mini">
    <div class="icon">🧾</div>
    <div class="info">
      <div class="label">IVA a pagar</div>
      <div class="value"><?= clp($t['iva_pagar']) ?></div>
      <div class="trend"><?= periodoLegible($periodo) ?></div>
    </div>
  </div>
</div>


<div class="grid-2" style="margin-bottom:1.25rem">
  <div class="card chart-card">
    <div class="card-header"><h3>Ingreso neto diario</h3></div>
    <?php if ($trendData): ?>
      <?php
        $chartPoints = [];
        $count = count($trendNeto);
        $step = $count > 1 ? 80 / ($count - 1) : 0;
        foreach ($trendNeto as $index => $value) {
            $x = 10 + ($step * $index);
            $y = 90 - (($value + $netRange) / ($netRange * 2) * 80);
            $chartPoints[] = sprintf('%.2f,%.2f', $x, $y);
        }
        $chartPath = implode(' L ', $chartPoints);
        $chartAreaPath = 'M10,90 L' . $chartPath . ' L90,90 Z';
      ?>
      <div class="chart-figure">
        <svg viewBox="0 0 100 100" class="chart-line-svg" aria-label="Tendencia neta">
          <path d="M10,90 L90,90" stroke="var(--border)" stroke-width=".5" />
          <path d="M10,10 L10,90" stroke="var(--border)" stroke-width=".5" />
          <path d="M<?= $chartPath ?>" class="chart-line-path" />
          <path d="<?= $chartAreaPath ?>" fill="url(#heroGradient)" opacity=".6" />
          <?php foreach ($chartPoints as $point): ?>
            <?php list($px, $py) = explode(',', $point); ?>
            <circle cx="<?= $px ?>" cy="<?= $py ?>" r="1.6" fill="var(--primary)" />
          <?php endforeach; ?>
        </svg>
      </div>
      <div class="chart-legend">
        <span><span class="chart-dot" style="background:var(--primary)"></span> Neto diario</span>
      </div>
    <?php else: ?>
      <p class="muted">No hay registros para mostrar este gráfico.</p>
    <?php endif; ?>
  </div>

<div class="grid-2 dashboard-main-row" style="margin-bottom:1.25rem">
  <div class="card chart-card">
    <div class="card-header"><h3>Ingresos vs Egresos</h3></div>
    <?php if ($trendData): ?>
      <div class="bar-chart">
        <?php foreach ($trendData as $index => $row): ?>
          <?php $ing = (float)$trendIncome[$index]; $eg = (float)$trendExpense[$index]; ?>
          <div class="bar-column" title="<?= e(substr($row['fecha'], 8, 2)) ?>: Ingresos <?= clp($ing) ?>, Egresos <?= clp($eg) ?>">
            <div class="bar-group">
              <div class="bar bar-income" style="height:<?= round($ing / max(1, $maxTrend) * 100, 1) ?>%"></div>
              <div class="bar bar-expense" style="height:<?= round($eg / max(1, $maxTrend) * 100, 1) ?>%"></div>
            </div>
            <span class="bar-label"><?= e(substr($row['fecha'], 8, 2)) ?></span>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="chart-legend" style="justify-content:center">
        <span><span class="chart-dot" style="background:linear-gradient(90deg,rgba(5,150,105,.9),rgba(34,197,94,.9))"></span> Ingresos</span>
        <span><span class="chart-dot" style="background:linear-gradient(90deg,rgba(220,38,38,.9),rgba(251,146,60,.9))"></span> Egresos</span>
      </div>
    <?php else: ?>
      <p class="muted">No hay datos para mostrar este gráfico.</p>
    <?php endif; ?>
  </div>
  <div class="card">
    <div class="card-header"><h3>Top categorías</h3></div>
    <?php if ($topCategories): ?>
      <div class="top-categories-list">
        <?php foreach ($topCategories as $category): ?>
          <div class="category-row">
            <div>
              <strong><?= e($category['categoria']) ?></strong><br>
              <small class="muted"><?= e(ucfirst($category['tipo'])) ?></small>
            </div>
            <div class="category-value"><?= clp($category['total']) ?></div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <p class="muted">No hay categorías para mostrar.</p>
    <?php endif; ?>
  </div>
</div>

<div class="grid-4" style="margin-bottom:1.25rem">
  <div class="kpi green">
    <div class="label">Ingresos del período</div>
    <div class="value"><?= clp($totalesIE['total_ingresos']) ?></div>
    <div class="muted"><?= (int)$totalesIE['docs_ingresos'] ?> movimientos</div>
  </div>
  <div class="kpi red">
    <div class="label">Egresos del período</div>
    <div class="value"><?= clp($totalesIE['total_egresos']) ?></div>
    <div class="muted"><?= (int)$totalesIE['docs_egresos'] ?> movimientos</div>
  </div>
  <div class="kpi <?= ($totalesIE['total_ingresos'] - $totalesIE['total_egresos']) >= 0 ? 'blue' : 'red' ?>">
    <div class="label">Saldo neto</div>
    <div class="value"><?= clp($totalesIE['total_ingresos'] - $totalesIE['total_egresos']) ?></div>
    <div class="muted">Ingresos - Egresos</div>
  </div>
  <div class="kpi">
    <div class="label">Ratio</div>
    <div class="value" style="font-size:1.2rem">
      <?php if ($totalesIE['total_egresos'] > 0): ?>
        <?= number_format($totalesIE['total_ingresos'] / $totalesIE['total_egresos'], 2) ?>x
      <?php else: ?>
        —
      <?php endif; ?>
    </div>
    <div class="muted">Ingresos / Egresos</div>
  </div>
</div>

<div class="grid-2">
  <div class="card">
    <div class="card-header"><h3>Resumen de IVA · <?= periodoLegible($periodo) ?></h3></div>
    <div class="table-wrap">
      <table>
        <tbody>
          <tr><td>IVA Débito (ventas)</td><td class="text-right mono"><?= clp($t['iva_debito']) ?></td></tr>
          <tr><td>IVA Crédito (compras)</td><td class="text-right mono"><?= clp($t['iva_credito']) ?></td></tr>
          <tr><td><strong>IVA a pagar al SII</strong></td>
              <td class="text-right mono"><strong><?= clp($t['iva_pagar']) ?></strong></td></tr>
          <tr><td>Remanente crédito fiscal</td><td class="text-right mono"><?= clp($t['remanente']) ?></td></tr>
        </tbody>
      </table>
    </div>
    <div style="margin-top:1rem">
      <a href="<?= BASE_URL ?>/app/f29.php?periodo=<?= e($periodo) ?>" class="btn btn-sm">Ir al F29</a>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><h3>Últimos Ingresos/Egresos</h3>
      <a href="<?= BASE_URL ?>/app/ingresos_egresos.php" class="btn btn-sm btn-ghost">Ver todos</a></div>
    <?php if (!$ultimosIE): ?>
      <p class="muted">Sin movimientos registrados.</p>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead><tr><th>Fecha</th><th>Tipo</th><th>Descripción</th><th class="text-right">Monto</th></tr></thead>
          <tbody>
            <?php foreach ($ultimosIE as $ie): ?>
              <tr>
                <td><?= e($ie['fecha']) ?></td>
                <td><span class="badge <?= $ie['tipo']==='ingreso'?'badge-green':'badge-red' ?>">
                  <?= $ie['tipo']==='ingreso'?'💰 Ingreso':'💸 Egreso' ?></span></td>
                <td><?= e($ie['descripcion']) ?><br><small class="muted"><?= e($ie['categoria']) ?></small></td>
                <td class="text-right mono <?= $ie['tipo']==='ingreso'?'text-success':'text-danger' ?>">
                  <?= ($ie['tipo']==='ingreso'?'+':'-') ?> <?= clp($ie['monto']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>

<div class="grid-2" style="margin-top:1.25rem">
  <div class="card">
    <div class="card-header"><h3>Últimos asientos</h3>
      <a href="<?= BASE_URL ?>/app/asientos.php" class="btn btn-sm btn-ghost">Ver todos</a></div>
    <?php if (!$ultimos): ?>
      <p class="muted">Sin asientos registrados.</p>
    <?php else: ?>
      <div class="table-wrap">
        <table>
          <thead><tr><th>N°</th><th>Fecha</th><th>Glosa</th></tr></thead>
          <tbody>
            <?php foreach ($ultimos as $a): ?>
              <tr><td>#<?= (int)$a['numero'] ?></td><td><?= e($a['fecha']) ?></td>
                  <td><?= e($a['glosa']) ?></td></tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
    <div style="margin-top:1rem;display:flex;gap:.6rem">
      <span class="badge badge-blue"><?= $nCuentas ?> cuentas</span>
      <span class="badge badge-gray"><?= $nAsientos ?> asientos</span>
    </div>
  </div>
</div>
</div>
<?php require_once __DIR__ . '/../includes/app_footer.php'; ?>
