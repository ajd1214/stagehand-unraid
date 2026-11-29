<?php
// Stats tab. Everything is worked out from small TSV files in the state folder when this tab is
// opened (no background work, no media-server calls, never touches a disk). All tabs share one page,
// so every PHP and JS name here starts with shs.
require_once '/usr/local/emhttp/plugins/stagehand/stats.php';
$shs_cfg = [];
foreach (['/usr/local/emhttp/plugins/stagehand/default.cfg', '/boot/config/plugins/stagehand/stagehand.cfg'] as $shs_f) {
  if (!is_file($shs_f)) continue;
  foreach (file($shs_f, FILE_IGNORE_NEW_LINES) as $shs_l) if (preg_match('/^([A-Z_][A-Z0-9_]*)="(.*)"\s*$/', rtrim($shs_l, "\r"), $shs_m)) $shs_cfg[$shs_m[1]] = $shs_m[2];
}
$shs_dir = rtrim($shs_cfg['STATE_DIR'] ?? '/mnt/user/appdata/stagehand', '/') . '/stats';
$shs_t0 = microtime(true);
$shs_S = shs_compute($shs_dir, $_GET['range'] ?? '30d', $_GET['by'] ?? 'auto');
$shs_ms = round((microtime(true) - $shs_t0) * 1000);
$shs_users = ($shs_cfg['STATS_USERS'] ?? 'yes') === 'yes';

function shs_h($s) { return htmlspecialchars((string)$s, ENT_QUOTES); }
function shs_n($v, $d = 0) { return $v === null ? '–' : number_format($v, $d); }
function shs_pct($v) { return $v === null ? '–' : round($v * 100) . '%'; }
function shs_gb($v) { return $v >= 1000 ? number_format($v / 1000, 2) . ' TB' : number_format($v, $v >= 100 ? 0 : 1) . ' GB'; }
function shs_pl($n, $w) { return number_format($n) . ' ' . $w . ($n == 1 ? '' : 's'); }
function shs_hrs($m) { return $m >= 6000 ? number_format($m / 60) . ' h' : ($m >= 60 ? number_format($m / 60, 1) . ' h' : round($m) . ' min'); }

// Stacked bar chart, inline SVG. $series: name => [bucket => value]; tooltips via <title>.
// Axis text is HTML around the SVG: the SVG stretches to the card width, which would distort SVG text.
function shs_axes($svg, $top, $labels, $h) {
  $n = count($labels); $step = max(1, (int)ceil($n / 7)); $x = '';
  for ($i = 0; $i < $n; $i += $step) { $pc = round($i / max(1, $n) * 100, 2); $x .= "<span style='left:$pc%" . ($pc > 85 ? ";transform:translateX(-100%)" : '') . "'>" . shs_h($labels[$i]) . "</span>"; }
  return "<div class='shs-chart'><span class='shs-ymax'>" . shs_h($top) . "</span>$svg<div class='shs-x'>$x</div></div>";
}
function shs_bars($series, $colors, $labels, $fmt, $h = 150) {
  $names = array_keys($series); $n = count(reset($series) ?: []);
  if (!$n) return '<div class="shs-none">no data</div>';
  $tot = array_fill(0, $n, 0); $vals = [];
  foreach ($names as $k) { $vals[$k] = array_values($series[$k]); foreach ($vals[$k] as $i => $v) $tot[$i] += $v; }
  if (!array_sum($tot)) return '<div class="shs-none">none in this range</div>';
  $max = max($tot); $W = 1000; $bw = $W / $n; $gap = $n > 60 ? 0 : min(4, $bw * 0.2);
  $o = "<svg class='shs-svg' viewBox='0 0 $W $h' preserveAspectRatio='none' style='height:{$h}px'>";
  foreach ([0.5, 1] as $g) { $y = $h - $g * $h; $o .= "<line x1='0' x2='$W' y1='$y' y2='$y' class='shs-grid'/>"; }
  for ($i = 0; $i < $n; $i++) {
    $y = $h; $tip = $labels[$i] ?? '';
    foreach ($names as $k) if ($vals[$k][$i]) $tip .= "\n" . "$k: " . $fmt($vals[$k][$i]);
    $o .= "<g><title>" . shs_h($tip) . "</title><rect x='" . ($i * $bw) . "' y='0' width='$bw' height='$h' fill='transparent'/>";
    foreach ($names as $k) {
      $v = $vals[$k][$i]; if (!$v) continue;
      $bh = $v / $max * $h; $y -= $bh;
      $o .= "<rect x='" . round($i * $bw + $gap / 2, 2) . "' y='" . round($y, 2) . "' width='" . round(max(1, $bw - $gap), 2) . "' height='" . round($bh, 2) . "' fill='{$colors[$k]}'/>";
    }
    $o .= '</g>';
  }
  return shs_axes($o . '</svg>', $fmt($max), $labels, $h);
}
// Area chart for one series (null = no reading in that bucket).
function shs_area($vals, $labels, $fmt, $color, $h = 130) {
  $v = array_values($vals); $n = count($v); $real = array_filter($v, fn($x) => $x !== null);
  if (!$real) return '<div class="shs-none">no data yet (a reading is taken at every hourly clean run)</div>';
  $max = max($real) ?: 1; $W = 1000; $dx = $n > 1 ? $W / ($n - 1) : $W; $pts = []; $last = null;
  foreach ($v as $i => $x) { if ($x === null) $x = $last; if ($x === null) continue; $last = $x; $pts[] = round($i * $dx, 1) . ',' . round($h - $x / $max * $h, 1); }
  $o = "<svg class='shs-svg' viewBox='0 0 $W $h' preserveAspectRatio='none' style='height:{$h}px'>";
  foreach ([0.5, 1] as $g) { $y = $h - $g * $h; $o .= "<line x1='0' x2='$W' y1='$y' y2='$y' class='shs-grid'/>"; }
  if (count($pts) === 1) { $y = explode(',', $pts[0])[1]; $pts = ["0,$y", "$W,$y"]; }
  if ($pts) {
    $first = explode(',', $pts[0])[0]; $lastx = explode(',', end($pts))[0];
    $o .= "<polygon points='$first,$h " . implode(' ', $pts) . " $lastx,$h' fill='$color' opacity='.25'/><polyline points='" . implode(' ', $pts) . "' fill='none' stroke='$color' stroke-width='2' vector-effect='non-scaling-stroke'/>";
  }
  foreach ($v as $i => $x) if ($x !== null) $o .= "<circle cx='" . round($i * $dx, 1) . "' cy='" . round($h - $x / $max * $h, 1) . "' r='6' fill='transparent'><title>" . shs_h(($labels[$i] ?? '') . "\n" . $fmt($x)) . "</title></circle>";
  return shs_axes($o . '</svg>', $fmt($max), $labels, $h);
}
// Horizontal bars as HTML rows: [label, value, text, optional share of value that is "good"].
function shs_rows($rows, $color = '#3b82c4') {
  if (!$rows) return '<div class="shs-none">no data</div>';
  $max = max(array_column($rows, 1)) ?: 1; $o = '<div class="shs-rows">';
  foreach ($rows as $r) {
    $w = round($r[1] / $max * 100, 1); $sub = isset($r[3]) ? round($r[3] * $w, 1) : null;
    $o .= "<div class='shs-row' title='" . shs_h($r[0] . ': ' . $r[2]) . "'><span class='shs-rl'>" . shs_h($r[0]) . "</span><span class='shs-rb'><span style='width:$w%;background:$color" . ($sub !== null ? ';opacity:.45' : '') . "'></span>"
      . ($sub !== null ? "<span style='width:$sub%;background:$color;position:absolute;left:0;top:0;bottom:0'></span>" : '') . "</span><span class='shs-rv'>" . shs_h($r[2]) . "</span></div>";
  }
  return $o . '</div>';
}

$shs_c = ['SSD' => '#2fa36b', 'Array disk' => '#e08a2e', 'Other' => '#8a8f98'];
$shs_lab = $shs_S['bucket_labels'];
$shs_T = $shs_S['tiles'];
$shs_q = fn($r, $b) => "location.search='range=$r&by=$b'";   // not a link: Unraid treats ?query links as external
?>
<style>
#shs{--shs-line:rgba(127,127,127,.25);max-width:1800px}
#shs .shs-bar{display:flex;flex-wrap:wrap;gap:6px 18px;align-items:center;margin:4px 0 12px}
#shs .shs-bar .shs-btn{cursor:pointer;display:inline-block;padding:2px 9px;border-radius:12px;border:1px solid var(--shs-line);text-decoration:none;color:inherit;font-size:.92em}
#shs .shs-bar .shs-btn.on{background:#2fa36b;border-color:#2fa36b;color:#fff}
#shs .shs-tiles{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:10px;margin-bottom:14px}
#shs .shs-tile{border:1px solid var(--shs-line);border-radius:6px;padding:10px 12px}
#shs .shs-tile b{display:block;font-size:1.7em;line-height:1.2;font-weight:600}
#shs .shs-tile span{opacity:.75;font-size:.9em}
#shs .shs-tile small{display:block;opacity:.6;font-size:.8em;margin-top:2px}
#shs .shs-grid2{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(380px,100%),1fr));gap:14px 24px}
#shs .shs-card{margin-bottom:14px}
#shs .shs-card h4{margin:6px 0 6px;font-size:1em;font-weight:600}
#shs .shs-card h4 small{font-weight:400;opacity:.65;margin-left:6px}
#shs .shs-svg{width:100%;display:block;overflow:visible}
#shs .shs-grid{stroke:var(--shs-line);stroke-width:1;vector-effect:non-scaling-stroke}
#shs .shs-chart{position:relative}
#shs .shs-ymax{position:absolute;left:2px;top:-1px;font-size:11px;opacity:.6;pointer-events:none}
#shs .shs-x{position:relative;height:16px;font-size:11px;opacity:.6}
#shs .shs-x span{position:absolute;top:2px;white-space:nowrap}
#shs .shs-legend{font-size:.85em;opacity:.85;margin:2px 0 4px}
#shs .shs-legend i{display:inline-block;width:10px;height:10px;border-radius:2px;margin:0 4px 0 10px;vertical-align:-1px}
#shs .shs-rows{display:flex;flex-direction:column;gap:4px}
#shs .shs-row{display:grid;grid-template-columns:minmax(90px,38%) 1fr auto;gap:8px;align-items:center;font-size:.92em}
#shs .shs-rl{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
#shs .shs-rb{position:relative;height:12px;background:rgba(127,127,127,.12);border-radius:3px;overflow:hidden}
#shs .shs-rb span:first-child{position:absolute;left:0;top:0;bottom:0;border-radius:3px}
#shs .shs-rv{opacity:.8;white-space:nowrap;font-variant-numeric:tabular-nums}
#shs .shs-heat{display:grid;grid-template-columns:34px repeat(24,1fr);gap:2px;font-size:10px}
#shs .shs-heat div{height:16px;border-radius:2px}
#shs .shs-heat .lab{opacity:.6;height:auto;line-height:16px}
#shs .shs-none{opacity:.6;font-style:italic;padding:8px 0}
#shs table.shs-t{width:100%;border-collapse:collapse;font-size:.92em}
#shs table.shs-t td,#shs table.shs-t th{padding:3px 6px;border-bottom:1px solid var(--shs-line);text-align:left}
#shs .shs-note{opacity:.6;font-size:.85em}
</style>
<div id="shs">
<div class="title"><span class="left"><i class="fa fa-bar-chart title"></i>Stagehand stats</span>
<span class="right shs-note"><label style="margin-right:12px;cursor:pointer"><input type="checkbox" id="shs-auto" checked> Auto-refresh every minute</label>updated <?=date('H:i:s')?> · worked out in <?=$shs_ms?> ms<?= $shs_S['first'] ? ' · records since ' . date('M j, Y', $shs_S['first']) : '' ?></span></div>

<div class="shs-bar">
  <span>Range
  <?php foreach (['24h' => '24 h', '7d' => '7 days', '30d' => '30 days', '90d' => '90 days', '1y' => 'Year', 'all' => 'All'] as $k => $t): ?>
    <span role="button" class="shs-btn <?= $shs_S['range'] === $k ? 'on' : '' ?>" onclick="<?=$shs_q($k, 'auto')?>"><?=$t?></span>
  <?php endforeach; ?></span>
  <span>Group by
  <?php foreach (['hour', 'day', 'week', 'month'] as $b): ?>
    <span role="button" class="shs-btn <?= $shs_S['by'] === $b ? 'on' : '' ?>" onclick="<?=$shs_q($shs_S['range'], $b)?>"><?=ucfirst($b)?></span>
  <?php endforeach; ?></span>
</div>

<?php if ($shs_S['empty']): ?>
<p class="shs-none">No stats yet. Records start with this version: plays and watch time as soon as something plays, copies and releases as Stagehand works.
<?= (($shs_cfg['STATS'] ?? 'yes') !== 'yes') ? '<b>Keep stats is set to No in the settings.</b>' : '' ?></p>
<?php endif; ?>

<div class="shs-tiles">
  <div class="shs-tile"><span>Plays</span><b><?=shs_n($shs_T['plays'])?></b><small><?=shs_hrs($shs_T['watch_h'] * 60)?> watched</small></div>
  <div class="shs-tile"><span>Started from the SSD</span><b><?=shs_pct($shs_T['hit_rate'])?></b><small>plays whose copy was already waiting</small></div>
  <div class="shs-tile"><span>Watch time from the SSD</span><b><?=shs_pct($shs_T['ssd_share'])?></b><small><?=shs_hrs($shs_S['minutes'][0])?> SSD · <?=shs_hrs($shs_S['minutes'][1])?> array</small></div>
  <div class="shs-tile"><span>Kept off the array</span><b><?=shs_gb($shs_T['gb_off_array'])?></b><small>size of files played from the SSD (est.)</small></div>
  <div class="shs-tile"><span>Disk naps protected</span><b><?=shs_n($shs_T['naps'])?></b><small>plays whose array disk was asleep</small></div>
  <div class="shs-tile"><span>Copied to the SSD</span><b><?=shs_gb($shs_T['gb_copied'])?></b><small><?=shs_pl($shs_T['copies'], 'file')?></small></div>
  <div class="shs-tile"><span>Live switch</span><b><?= $shs_T['switch_ms'] === null ? '–' : shs_n($shs_T['switch_ms']) . ' ms' ?></b><small><?=$shs_T['switches'] == 1 ? '1 switch' : number_format($shs_T['switches']) . ' switches'?> · <?=shs_pct($shs_T['switch_ok'])?> worked</small></div>
  <div class="shs-tile"><span>Next-episode hit rate</span><b><?=shs_pct($shs_S['prefetch']['rate'])?></b><small><?=shs_n($shs_S['prefetch']['played'])?> of <?=shs_n($shs_S['prefetch']['copied'])?> copied ahead were watched</small></div>
</div>

<div class="shs-card"><h4>Watch time<small>minutes of playback, by where it was read from</small></h4>
<div class="shs-legend"><i style="background:<?=$shs_c['SSD']?>"></i>SSD<i style="background:<?=$shs_c['Array disk']?>"></i>Array disk<i style="background:<?=$shs_c['Other']?>"></i>Not read right then (buffered, paused)</div>
<?=shs_bars(['SSD' => $shs_S['watch']['pool'], 'Array disk' => $shs_S['watch']['array'], 'Other' => $shs_S['watch']['other']], $shs_c, $shs_lab, fn($v) => shs_hrs($v))?></div>

<div class="shs-grid2">
<div class="shs-card"><h4>Plays<small>where each play started</small></h4>
<?=shs_bars(['SSD' => $shs_S['plays_by']['pool'], 'Array disk' => $shs_S['plays_by']['array'], 'Other' => $shs_S['plays_by']['other']], $shs_c, $shs_lab, fn($v) => number_format($v))?></div>

<div class="shs-card"><h4>When the house watches<small>watch time by weekday and hour</small></h4>
<?php $shs_hmax = max(array_map('max', $shs_S['heat'])) ?: 1; $shs_days = [1 => 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun']; ?>
<div class="shs-heat"><div class="lab"></div><?php for ($h = 0; $h < 24; $h++): ?><div class="lab"><?= $h % 3 === 0 ? $h : '' ?></div><?php endfor; ?>
<?php foreach ($shs_days as $d => $dn): ?><div class="lab"><?=$dn?></div><?php for ($h = 0; $h < 24; $h++): $v = $shs_S['heat'][$d][$h]; ?>
<div title="<?=$dn?> <?=sprintf('%02d:00', $h)?> · <?=shs_hrs($v)?>" style="background:<?=$shs_c['SSD']?>;opacity:<?= $v ? round(0.15 + 0.85 * $v / $shs_hmax, 2) : 0.06 ?>"></div><?php endfor; endforeach; ?></div></div>
</div>

<div class="shs-grid2">
<div class="shs-card"><h4>Next episodes<small>copied ahead while the one before played</small></h4>
<table class="shs-t">
<tr><td>Copied ahead</td><td><?=shs_n($shs_S['prefetch']['copied'])?></td></tr>
<tr><td>Watched later</td><td><?=shs_n($shs_S['prefetch']['played'])?> (<?=shs_pct($shs_S['prefetch']['rate'])?>)</td></tr>
<tr><td>Released without being watched</td><td><?=shs_n($shs_S['prefetch']['wasted'])?> (<?=shs_gb($shs_S['prefetch']['wasted_gb'])?>)</td></tr>
<tr><td>Longest binge</td><td><?php if ($shs_S['binge']): $b = $shs_S['binge']; ?><b><?=shs_pl($b['n'], 'episode')?></b> of <?=shs_h($b['show'])?><?= $shs_users && $b['u'] !== '-' ? ' by ' . shs_h($b['u']) : '' ?>, <?=date('M j', $b['start'])?><?= date('Ymd', $b['start']) !== date('Ymd', $b['last']) ? '–' . date('M j', $b['last']) : '' ?><?php else: ?>–<?php endif; ?></td></tr>
</table></div>

<div class="shs-card"><h4>Most rewatched<small>same episode or movie on different days</small></h4>
<?=shs_rows(array_map(fn($k, $v) => [$k, $v, "$v days"], array_keys($shs_S['rewatch']), $shs_S['rewatch']), '#9b6bd1')?></div>
</div>

<div class="shs-grid2">
<div class="shs-card"><h4>Top titles<small>plays · solid part started from the SSD</small></h4>
<?=shs_rows(array_map(fn($k, $v) => [$k, $v['n'], shs_pl($v['n'], 'play'), $v['n'] ? $v['ssd'] / $v['n'] : 0], array_keys($shs_S['top']), $shs_S['top']), $shs_c['SSD'])?></div>

<div class="shs-card"><h4>By viewer<small>watch time · solid part read from the SSD</small></h4>
<?php if (!$shs_users && count($shs_S['viewers']) <= 1): ?><div class="shs-none">Stats per viewer is set to No in the settings.</div>
<?php else: echo shs_rows(array_map(fn($u, $v) => [$u === '-' ? '(unknown)' : $u, max(1, array_sum($v['min'])), shs_hrs(array_sum($v['min'])) . ' · ' . shs_pl($v['plays'], 'play'), array_sum($v['min']) ? $v['min'][0] / array_sum($v['min']) : 0], array_keys($shs_S['viewers']), $shs_S['viewers']), '#3b82c4'); endif; ?></div>
</div>

<div class="shs-grid2">
<div class="shs-card"><h4>Array disks<small>copies made from each disk · plays it slept through</small></h4>
<?=shs_rows(array_map(fn($d, $v) => [$d, $v['copies'], ($v['copies'] == 1 ? '1 copy' : number_format($v['copies']) . ' copies') . ' · ' . shs_gb($v['gb']) . ' · ' . shs_pl($v['naps'], 'nap')], array_keys($shs_S['disks']), $shs_S['disks']), $shs_c['Array disk'])?></div>

<div class="shs-card"><h4>Space Stagehand holds on the SSD<small><?php if ($shs_S['pool_now']): $p = $shs_S['pool_now']; ?>now <?=shs_gb($p['bytes'] / 1e9)?> in <?=number_format($p['count'])?> files · <?=shs_gb($p['free'] / 1e9)?> free on the pool<?php endif; ?></small></h4>
<?=shs_area($shs_S['held'], $shs_lab, fn($v) => shs_gb($v), '#3b82c4')?></div>
</div>

<div class="shs-grid2">
<div class="shs-card"><h4>How long copies stayed<small><?=shs_n($shs_S['releases'])?> released in this range</small></h4>
<?=shs_rows(array_map(fn($k, $v) => [$k, $v, number_format($v)], array_keys($shs_S['held_hist']), $shs_S['held_hist']), '#3b82c4')?></div>
<div class="shs-card"><h4>What happened at release</h4>
<?=shs_rows(array_map(fn($k, $v) => [$k, $v, number_format($v)], array_keys($shs_S['release_out']), $shs_S['release_out']), '#5aa6a6')?></div>
</div>

<div class="shs-card"><h4>Warnings and errors</h4>
<div class="shs-legend"><i style="background:#d9534f"></i>Errors<i style="background:#e0b02e"></i>Warnings</div>
<?=shs_bars(['Errors' => $shs_S['health_by']['error'], 'Warnings' => $shs_S['health_by']['warn']], ['Errors' => '#d9534f', 'Warnings' => '#e0b02e'], $shs_lab, fn($v) => number_format($v), 90)?>
<?php if ($shs_S['health']): ?><table class="shs-t" style="margin-top:8px"><tr><th>Kind</th><th>What</th><th>Count</th><th>Last</th></tr>
<?php foreach (array_slice($shs_S['health'], 0, 12, true) as $k => $v): [$lvl, $cat] = explode("\t", $k, 2); ?>
<tr><td style="color:<?= $lvl === 'error' ? '#d9534f' : '#e0b02e' ?>"><?=$lvl?></td><td><?=shs_h($cat)?></td><td><?=number_format($v['n'])?></td><td><?=date('M j H:i', $v['last'])?></td></tr>
<?php endforeach; ?></table><p class="shs-note">Full messages are on the Log tab.</p><?php else: ?><div class="shs-none">none in this range</div><?php endif; ?>
</div>
<p class="shs-note">"Kept off the array" and "disk naps" are estimates: file size times plays from the SSD, and plays whose source disk Unraid reported as spun down when the play started.</p>
</div>
