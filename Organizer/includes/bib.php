<?php
/** Printable race bib (same look as the bibs on the runner's profile: event header and big number). Printable race bib markup, shared by the Bib Generation preview and the print sheet. */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../../Runner/includes/bib_format.php';

/** One uploaded bib design (artwork image) per event. The table is created automatically if it is missing. */
function bib_design_ensure_table(PDO $pdo): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $pdo->exec("CREATE TABLE IF NOT EXISTS bib_design (
        marathon_id   INT NOT NULL PRIMARY KEY,
        file_path     VARCHAR(255) NOT NULL,
        original_name VARCHAR(150) DEFAULT NULL,
        uploaded_by   INT DEFAULT NULL,
        uploaded_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        num_x         DECIMAL(5,2) NOT NULL DEFAULT 50.00,
        num_y         DECIMAL(5,2) NOT NULL DEFAULT 50.00
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // tables created before the movable bib number was added
    if (!$pdo->query("SHOW COLUMNS FROM bib_design LIKE 'num_x'")->fetch()) {
        $pdo->exec('ALTER TABLE bib_design ADD COLUMN num_x DECIMAL(5,2) NOT NULL DEFAULT 50.00, ADD COLUMN num_y DECIMAL(5,2) NOT NULL DEFAULT 50.00');
    }
}

/** Where the bib number sits on the artwork, as [x%, y%] of the bib (centre of the number). Default is the middle. */
function bib_number_pos(PDO $pdo, int $eventId): array
{
    if ($eventId < 1) return [50.0, 50.0];
    bib_design_ensure_table($pdo);
    $q = $pdo->prepare('SELECT num_x, num_y FROM bib_design WHERE marathon_id = ?');
    $q->execute([$eventId]);
    $r = $q->fetch();
    return $r ? [(float)$r['num_x'], (float)$r['num_y']] : [50.0, 50.0];
}

/** Relative path (from the Runner folder) of the event's uploaded bib design, or null to use the default look. */
function bib_design_path(PDO $pdo, int $eventId): ?string
{
    if ($eventId < 1) return null;
    bib_design_ensure_table($pdo);
    $q = $pdo->prepare('SELECT file_path FROM bib_design WHERE marathon_id = ?');
    $q->execute([$eventId]);
    return $q->fetchColumn() ?: null;
}

function bib_card(array $r, ?string $design = null, array $pos = [50.0, 50.0], string $prefix = '#'): string
{
    if ($design) {   // organizer's own artwork fills the bib; only the bib number is placed on top
        return '<article class="bib" style="border:0;background:#fff">'
            . '<img src="' . e(poster_url($design)) . '" alt="" style="position:absolute;inset:0;width:100%;height:100%;object-fit:cover">'
            . '<div class="bib-no" data-bib-no style="position:absolute;left:' . round($pos[0], 2) . '%;top:' . round($pos[1], 2) . '%;transform:translate(-50%,-50%);white-space:nowrap;text-shadow:0 0 8px #fff,0 0 3px #fff">' . e($prefix) . e($r['bib_number']) . '</div>'
            . '</article>';
    }
    return '<article class="bib">'
        . '<div class="bib-head">' . e($r['marathon_name']) . '</div>'
        . '<div class="bib-mid"><div class="bib-no">#' . e($r['bib_number']) . '</div></div>'
        . '</article>';
}
