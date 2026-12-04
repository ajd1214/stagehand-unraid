<?php
// Stagehand stats: reads the small TSV files stagehand.sh writes (state folder, stats/) and
// works out everything the Stats tab shows. Runs only when the tab is opened; touches no disk
// except the state folder.

function shs_read($file, $from = 0) {   // rows of a TSV file with epoch >= $from
    $out = [];
    if (!is_file($file)) return $out;
    $h = @fopen($file, 'r'); if (!$h) return $out;
    while (($l = fgets($h)) !== false) {
        $r = explode("\t", rtrim($l, "\r\n"));
        if (count($r) < 2 || (int)$r[0] < $from) continue;
        $out[] = $r;
    }
    fclose($h);
    return $out;
}

// "data_tv/tv_main/Show (2005) [tvdb-1]/Season 02/Show (2005) - S02E03 - Name [WEBDL]-GRP.mkv"
//   -> show "Show (2005)", label "Show (2005) - S02E03 - Name"
function shs_title($rel) {
    $p = explode('/', $rel); array_pop($p);
    $d = end($p) ?: $rel;
    if (preg_match('/^(season|specials|staffel|saison|temporada|stagione|seizoen)\b/i', $d) && count($p) > 1) $d = $p[count($p) - 2];
    return trim(preg_replace('/\s*[\[{][^\]}]*[\]}]/', '', $d)) ?: $d;
}
function shs_label($rel) {
    $b = pathinfo($rel, PATHINFO_FILENAME);
    $b = preg_replace('/\s*\[[^\]]*\].*$/', '', $b);
    return trim($b) ?: basename($rel);
}
function shs_is_episode($rel) { return (bool)preg_match('/S\d+E\d+/i', basename($rel)); }

// Range and bucket size. Buckets are aligned to local midnight / Monday / 1st of month.
function shs_range($r, $by, $now, $first) {
    $ranges = ['24h' => 86400, '7d' => 7 * 86400, '30d' => 30 * 86400, '90d' => 90 * 86400, '1y' => 365 * 86400, 'all' => 0];
    if (!isset($ranges[$r])) $r = '30d';
    $from = $ranges[$r] ? $now - $ranges[$r] : ($first ?: $now - 30 * 86400);
    $span = $now - $from;
    $auto = $span <= 2 * 86400 ? 'hour' : ($span <= 120 * 86400 ? 'day' : ($span <= 730 * 86400 ? 'week' : 'month'));
    $by = in_array($by, ['hour', 'day', 'week', 'month'], true) ? $by : $auto;
    $max = ['hour' => 24 * 31, 'day' => 800, 'week' => 600, 'month' => 600];
    $len = ['hour' => 3600, 'day' => 86400, 'week' => 7 * 86400, 'month' => 30 * 86400];
    if ($span / $len[$by] > $max[$by]) $by = $auto;   // too many bars: fall back
    return [$r, $by, $from, $auto];
}
function shs_bucket($t, $by) {
    switch ($by) {
        case 'hour': return (int)(floor($t / 3600) * 3600);
        case 'day': return strtotime(date('Y-m-d 00:00:00', $t));
        case 'week': return strtotime(date('Y-m-d 00:00:00', $t - ((int)date('N', $t) - 1) * 86400));
        default: return strtotime(date('Y-m-01 00:00:00', $t));
    }
}
function shs_buckets($from, $now, $by) {
    $out = []; $t = shs_bucket($from, $by);
    while ($t <= $now) {
        $out[$t] = 0;
        $t = $by === 'hour' ? $t + 3600 : ($by === 'day' ? strtotime('+1 day', $t) : ($by === 'week' ? strtotime('+1 week', $t) : strtotime('+1 month', $t)));
    }
    return $out;
}
function shs_blabel($t, $by) {
    return $by === 'hour' ? date('D H:00', $t) : ($by === 'day' ? date('M j', $t) : ($by === 'week' ? 'wk of ' . date('M j', $t) : date('M Y', $t)));
}

function shs_compute($dir, $r, $by, $now = null) {
    $now = $now ?? time();
    $ev = shs_read("$dir/events.tsv");
    $first = $ev ? (int)$ev[0][0] : 0;
    [$r, $by, $from, $auto] = shs_range($r, $by, $now, $first);
    $S = ['range' => $r, 'by' => $by, 'auto' => $auto, 'from' => $from, 'now' => $now, 'first' => $first, 'empty' => !$ev];

    // watch minutes: rolled-up hours plus ticks not yet rolled up
    $hours = [];   // hour => [user => [pool, array, other]]
    foreach (shs_read("$dir/hourly.tsv", $from - 3600) as $x) {
        if (count($x) < 6) continue;
        [$h, $u, , $p, $a, $o] = $x;
        foreach ([0 => $p, 1 => $a, 2 => $o] as $i => $v) $hours[(int)$h][$u][$i] = ($hours[(int)$h][$u][$i] ?? 0) + (int)$v;
    }
    $cls = ['pool' => 0, 'array' => 1, 'other' => 2];
    foreach (shs_read("$dir/ticks.tsv", $from) as $x) {
        if (count($x) < 4 || !isset($cls[$x[3]])) continue;
        $h = (int)(floor($x[0] / 3600) * 3600);
        $hours[$h][$x[1]][$cls[$x[3]]] = ($hours[$h][$x[1]][$cls[$x[3]]] ?? 0) + 1;
    }

    $B = shs_buckets($from, $now, $by);
    $watch = ['pool' => $B, 'array' => $B, 'other' => $B];
    $heat = array_fill(1, 7, array_fill(0, 24, 0));
    $min = [0, 0, 0]; $viewer = [];
    foreach ($hours as $h => $users) {
        if ($h < $from - 3599) continue;
        $b = shs_bucket($h, $by);
        foreach ($users as $u => $v) {
            for ($i = 0; $i < 3; $i++) {
                $m = $v[$i] ?? 0; if (!$m) continue;
                $min[$i] += $m;
                if (isset($watch[array_keys($cls)[$i]][$b])) $watch[array_keys($cls)[$i]][$b] += $m;
                $heat[(int)date('N', $h)][(int)date('G', $h)] += $m;
                $viewer[$u]['min'][$i] = ($viewer[$u]['min'][$i] ?? 0) + $m;
            }
        }
    }
    $S['watch'] = $watch; $S['heat'] = $heat; $S['minutes'] = $min;

    // events in range
    $plays = []; $copies = []; $switch = []; $rel = []; $pool = []; $health = [];
    $copyAll = []; $playAll = [];   // for prefetch matching across the edge of the range
    foreach ($ev as $x) {
        $x = array_pad($x, 9, '-');
        [$t, $type, $u, $srv, $disk, $bytes, $num, $info, $path] = $x;
        $t = (int)$t;
        if ($type === 'play') $playAll[$path][] = $t;
        if ($type === 'copy') $copyAll[] = $x;
        if ($t < $from) continue;
        switch ($type) {
            case 'play': $plays[] = ['t' => $t, 'u' => $u, 'srv' => $srv, 'disk' => $disk, 'bytes' => (float)$bytes, 'nap' => (int)$num, 'cls' => $info, 'rel' => $path]; break;
            case 'copy': $copies[] = ['t' => $t, 'disk' => $disk, 'bytes' => (float)$bytes, 'secs' => (int)$num, 'why' => $info, 'rel' => $path]; break;
            case 'switch': $switch[] = ['t' => $t, 'ms' => (int)$num, 'ok' => $info]; break;
            case 'release': $rel[] = ['t' => $t, 'disk' => $disk, 'bytes' => (float)$bytes, 'held' => (int)$num, 'info' => $info, 'rel' => $path]; break;
            case 'pool': $pool[] = ['t' => $t, 'bytes' => (float)$bytes, 'count' => (int)$num, 'free' => (float)$info]; break;
            case 'warn': case 'error': $health[] = ['t' => $t, 'lvl' => $type, 'cat' => $info]; break;
        }
    }

    // headline tiles
    $known = array_filter($plays, fn($p) => $p['cls'] === 'pool' || $p['cls'] === 'array');
    $hits = array_filter($plays, fn($p) => $p['cls'] === 'pool');
    $ok = array_filter($switch, fn($s) => $s['ok'] === 'ok');
    $S['tiles'] = [
        'plays' => count($plays),
        'hit_rate' => $known ? count($hits) / count($known) : null,
        'ssd_share' => array_sum($min) ? $min[0] / array_sum($min) : null,
        'gb_off_array' => array_sum(array_column($hits, 'bytes')) / 1e9,
        'naps' => array_sum(array_column($plays, 'nap')),
        'copies' => count($copies),
        'gb_copied' => array_sum(array_column($copies, 'bytes')) / 1e9,
        'sidecars' => count(array_filter($copies, fn($c) => $c['why'] === 'sidecar')),
        'switch_ms' => $ok ? array_sum(array_column($ok, 'ms')) / count($ok) : null,
        'switch_ok' => $switch ? count(array_filter($switch, fn($s) => $s['ok'] !== 'fail')) / count($switch) : null,
        'switches' => count($switch),
        'watch_h' => array_sum($min) / 60,
    ];

    // plays per bucket (SSD vs array vs other)
    $pb = ['pool' => $B, 'array' => $B, 'other' => $B];
    foreach ($plays as $p) { $b = shs_bucket($p['t'], $by); $c = isset($pb[$p['cls']]) ? $p['cls'] : 'other'; if (isset($pb[$c][$b])) $pb[$c][$b]++; }
    $S['plays_by'] = $pb;

    // prefetch: next-episode copies in range, and whether each was played after it was copied
    $next = array_filter($copies, fn($c) => $c['why'] === 'next');
    $used = 0;
    foreach ($next as $c) {
        foreach ($playAll[$c['rel']] ?? [] as $pt) if ($pt >= $c['t']) { $used++; break; }
    }
    $wasted = array_filter($rel, fn($r) => preg_match('/^(deleted|mover):next:0$/', $r['info']));
    $S['prefetch'] = ['copied' => count($next), 'played' => $used, 'rate' => $next ? $used / count($next) : null,
        'wasted' => count($wasted), 'wasted_gb' => array_sum(array_column($wasted, 'bytes')) / 1e9];

    // binges: back-to-back episodes of one show by one viewer, each started within 3 hours of the last
    usort($plays, fn($a, $b) => $a['t'] <=> $b['t']);
    $run = []; $best = null;
    foreach ($plays as $p) {
        if (!shs_is_episode($p['rel'])) continue;
        $k = $p['u'] . "\t" . shs_title($p['rel']);
        $cur = &$run[$k];
        if ($cur && $p['t'] - $cur['last'] <= 3 * 3600) {
            if (!isset($cur['eps'][$p['rel']])) { $cur['eps'][$p['rel']] = 1; $cur['n']++; }
            $cur['last'] = $p['t'];
        } else $cur = ['n' => 1, 'start' => $p['t'], 'last' => $p['t'], 'eps' => [$p['rel'] => 1], 'show' => shs_title($p['rel']), 'u' => $p['u']];
        if (!$best || $cur['n'] > $best['n']) $best = $cur;
        unset($cur);
    }
    $S['binge'] = $best ? ['n' => $best['n'], 'show' => $best['show'], 'u' => $best['u'], 'start' => $best['start'], 'last' => $best['last']] : null;

    // top titles, most rewatched, viewers
    $top = []; $re = [];
    foreach ($plays as $p) {
        $s = shs_title($p['rel']);
        $top[$s]['n'] = ($top[$s]['n'] ?? 0) + 1;
        $top[$s]['ssd'] = ($top[$s]['ssd'] ?? 0) + ($p['cls'] === 'pool' ? 1 : 0);
        $re[$p['rel']][date('Y-m-d', $p['t'])] = 1;
        $viewer[$p['u']]['plays'] = ($viewer[$p['u']]['plays'] ?? 0) + 1;
        $viewer[$p['u']]['ssd'] = ($viewer[$p['u']]['ssd'] ?? 0) + ($p['cls'] === 'pool' ? 1 : 0);
    }
    uasort($top, fn($a, $b) => $b['n'] <=> $a['n']);
    $S['top'] = array_slice($top, 0, 10, true);
    $rw = [];
    foreach ($re as $path => $days) if (count($days) > 1) $rw[shs_label($path)] = count($days);
    arsort($rw); $S['rewatch'] = array_slice($rw, 0, 5, true);
    foreach ($viewer as $u => &$v) { $v['plays'] = $v['plays'] ?? 0; $v['ssd'] = $v['ssd'] ?? 0; $v['min'] = ($v['min'] ?? []) + [0, 0, 0]; }
    unset($v);
    uasort($viewer, fn($a, $b) => array_sum($b['min']) <=> array_sum($a['min']) ?: $b['plays'] <=> $a['plays']);
    $S['viewers'] = $viewer;

    // array disks: copies and naps per source disk
    $disks = [];
    foreach ($copies as $c) if (preg_match('/^disk\d+$/', $c['disk'])) {
        $disks[$c['disk']]['copies'] = ($disks[$c['disk']]['copies'] ?? 0) + 1;
        $disks[$c['disk']]['gb'] = ($disks[$c['disk']]['gb'] ?? 0) + $c['bytes'] / 1e9;
    }
    foreach ($plays as $p) if ($p['nap'] && preg_match('/^disk\d+$/', $p['disk'])) $disks[$p['disk']]['naps'] = ($disks[$p['disk']]['naps'] ?? 0) + 1;
    foreach ($disks as &$d) $d += ['copies' => 0, 'gb' => 0, 'naps' => 0];
    unset($d);
    uksort($disks, 'strnatcmp'); $S['disks'] = $disks;

    // pool: space held over time (largest snapshot per bucket), current state
    $held = []; foreach ($B as $b => $_) $held[$b] = null;
    foreach ($pool as $p) { $b = shs_bucket($p['t'], $by); if (array_key_exists($b, $held)) $held[$b] = max($held[$b] ?? 0, $p['bytes'] / 1e9); }
    $S['held'] = $held; $S['pool_now'] = $pool ? end($pool) : null;

    // releases: how long copies stayed, and what happened to them
    $hist = ['< 6 h' => 0, '6–24 h' => 0, '1–3 days' => 0, '3–7 days' => 0, '7+ days' => 0];
    $out = ['Released, had been played' => 0, 'Released, never played' => 0, 'Handed to the mover' => 0];
    foreach ($rel as $x) {
        if (str_contains($x['info'], ':sidecar:')) continue;   // subtitles follow their video; never "played"
        $h = $x['held'] / 3600;
        $hist[$h < 6 ? '< 6 h' : ($h < 24 ? '6–24 h' : ($h < 72 ? '1–3 days' : ($h < 168 ? '3–7 days' : '7+ days')))]++;
        if (str_starts_with($x['info'], 'mover')) $out['Handed to the mover']++;
        elseif (str_ends_with($x['info'], ':0')) $out['Released, never played']++;
        else $out['Released, had been played']++;
    }
    $S['held_hist'] = $hist; $S['release_out'] = $out; $S['releases'] = array_sum($out);

    // health: counts by category, per bucket
    $cats = [];
    foreach ($health as $h) {
        $k = $h['lvl'] . "\t" . $h['cat'];
        $cats[$k]['n'] = ($cats[$k]['n'] ?? 0) + 1; $cats[$k]['last'] = $h['t'];
    }
    uasort($cats, fn($a, $b) => $b['last'] <=> $a['last']);
    $hb = ['error' => $B, 'warn' => $B];
    foreach ($health as $h) { $b = shs_bucket($h['t'], $by); if (isset($hb[$h['lvl']][$b])) $hb[$h['lvl']][$b]++; }
    $S['health'] = $cats; $S['health_by'] = $hb;
    $S['bucket_labels'] = array_map(fn($t) => shs_blabel($t, $by), array_keys($B));
    return $S;
}
