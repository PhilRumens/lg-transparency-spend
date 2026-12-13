<?php
/**
 * months_covered for ct_council_summary_fy — how many of the 12 FY months a
 * council actually has data for. Used by council.php's index to hide council-
 * years with fewer than 11 months (partial years distort the league table).
 *
 * A month counts as covered if ANY of:
 *   - a spend row has paid_date in that month (handles quarterly/annual files
 *     whose rows all sit under one `period` but span the year), or
 *   - a spend row has that `period`, or
 *   - a source for that period was fetched and confirmed zero tech rows
 *     (last_count=0 AND last_fetched set) — a real empty month, not a gap.
 * Joint/shared-service councils (JOINT_SPLITS) lend their months to each target.
 * Capped at 12. Requires lgam/config.php (db(), JOINT_SPLITS).
 */
function fill_months_covered(PDO $pdo, string $table): int
{
    $rows = $pdo->query("
        SELECT council, lad_code, p FROM (
          SELECT council, lad_code, DATE_FORMAT(paid_date,'%Y-%m') AS p
            FROM ct_transparency_spend WHERE internal_provider = 0 AND paid_date IS NOT NULL
          UNION
          SELECT council, lad_code, period FROM ct_transparency_spend
            WHERE internal_provider = 0 AND period REGEXP '^[0-9]{4}-[0-9]{2}$'
          UNION
          SELECT ss.council, cc.lad_code, ss.period FROM ct_spend_sources ss
            JOIN ct_council_config cc ON cc.council = ss.council
            WHERE ss.last_count = 0 AND ss.last_fetched IS NOT NULL
              AND ss.period REGEXP '^[0-9]{4}-[0-9]{2}$'
        ) x WHERE p IS NOT NULL
    ")->fetchAll(PDO::FETCH_NUM);

    $joint = defined('JOINT_SPLITS') ? JOINT_SPLITS : [];
    $months = []; // [lad][fy][ym] = true
    foreach ($rows as [$council, $lad, $p]) {
        $m  = (int)substr($p, 5, 2);
        $fy = $m >= 4 ? (int)substr($p, 0, 4) : (int)substr($p, 0, 4) - 1;
        $targets = isset($joint[$council]) ? array_keys($joint[$council]) : [];
        if ($lad) $targets[] = $lad;
        foreach ($targets as $t) $months[$t][$fy][$p] = true;
    }

    $upd = $pdo->prepare("UPDATE `$table` SET months_covered = ? WHERE lad_code = ? AND fy_year = ?");
    $n = 0;
    $pdo->beginTransaction();
    foreach ($months as $lad => $fys) {
        foreach ($fys as $fy => $set) {
            $upd->execute([min(12, count($set)), $lad, $fy]);
            $n += $upd->rowCount();
        }
    }
    $pdo->commit();
    return $n;
}
