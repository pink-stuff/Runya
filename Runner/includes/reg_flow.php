<?php
/** Shared pieces of the 3-step registration flow (details -> payment -> confirmed). */

function reg_stepper(int $active, array $labels = null): string
{
    $labels = $labels ?: ['Race Selection', 'Runner Details & Kit', 'Payment & Confirmation'];
    $out = '<ol class="stepper" aria-label="Registration progress">';
    foreach ($labels as $i => $label) {
        $n = $i + 1;
        $state = $n < $active ? 'done' : ($n === $active ? 'active' : 'todo');
        $out .= '<li class="step ' . $state . '"><span class="step-dot">' . ($state === 'done' ? ico('check') : $n) . '</span>'
              . '<span class="step-text"><small>Step ' . $n . ($state === 'done' ? ' · Completed' : ($state === 'active' ? ' · Active' : '')) . '</small><b>' . e($label) . '</b></span></li>';
    }
    return $out . '</ol>';
}

/** One registration with all the joined event/category/singlet data a page needs. Only the owner can load it. */
function load_registration(PDO $pdo, int $regId, int $userId): ?array
{
    $st = $pdo->prepare(
        "SELECT r.*, m.marathon_name, m.venue_name, m.event_datetime, m.event_type, m.organizer, m.kit_claim_note, m.poster_image, m.date_tba, m.time_tba, m.singlet_label, m.shirt_label, m.resident_label,
                mu.municipality_name,
                c.label AS cat_label, c.title AS cat_title, c.distance_km, c.wave_no, c.gun_start, c.reg_fee, c.resident_fee, c.singlet_mode, c.singlet_fee, c.shirt_mode, c.shirt_fee,
                s.name AS singlet_name,
                u.first_name, u.last_name, u.email, u.contact_number
           FROM registration r
           JOIN marathon m      ON m.marathon_id = r.marathon_id
           JOIN barangay b      ON b.barangay_id = m.barangay_id
           JOIN municipality mu ON mu.municipality_id = b.municipality_id
           JOIN category c      ON c.category_id = r.category_id
           JOIN user u          ON u.user_id = r.user_id
      LEFT JOIN singlet_option s ON s.singlet_id = r.singlet_id
          WHERE r.registration_id = ? AND r.user_id = ?"
    );
    $st->execute([$regId, $userId]);
    return $st->fetch() ?: null;
}

function reg_inclusions(PDO $pdo, int $categoryId): array
{
    $st = $pdo->prepare('SELECT i.inclusion_name FROM category_inclusion ci JOIN inclusion i ON i.inclusion_id = ci.inclusion_id WHERE ci.category_id = ? ORDER BY i.inclusion_id');
    $st->execute([$categoryId]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

/** One-line kit summary, e.g. "Singlet M • Shirt L" */
function reg_kit_summary(array $r): string
{
    $parts = [];
    if (!empty($r['with_singlet'])) $parts[] = ($r['singlet_label'] ?? 'Singlet') . ' ' . $r['singlet_size'];
    if (!empty($r['with_shirt']))   $parts[] = ($r['shirt_label'] ?? 'Shirt') . ' ' . $r['shirt_size'];
    return $parts ? implode(' • ', $parts) : 'Race bib & finisher items';
}

function reg_mini_event(array $r): string
{
    ob_start(); ?>
    <div class="sum-event">
        <div class="sum-thumb <?php echo e(event_poster_class($r)); ?>"><?php echo ico('directions_run'); ?></div>
        <div>
            <span class="sum-kicker"><?php echo e(($r['event_type'] ?: 'Fun Run') . ' • ' . ($r['cat_label'] ?? '')); ?></span>
            <b><?php echo e($r['marathon_name']); ?></b>
            <small><?php echo ico('calendar_month'); ?> <?php echo e(ev_dt('D, M j, Y', $r)); ?> • <?php echo e(ev_clock($r, $r['gun_start'] ?? null)); ?></small>
            <small><?php echo ico('location_on'); ?> <?php echo e($r['venue_name'] . ', ' . $r['municipality_name']); ?></small>
        </div>
    </div>
    <?php return ob_get_clean();
}
