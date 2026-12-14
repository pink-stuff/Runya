<?php
/**
 * Per-event bib settings the organizer controls on the Bib Generation page:
 *  - marathon.bib_prefix  text shown before the number on the bib ("#" by default, empty = number only)
 *  - marathon.bib_end     last bib number of the range (NULL = no upper limit)
 * The columns are added automatically the first time they are needed.
 */
if (!function_exists('bib_format_ensure')) {
    function bib_format_ensure(PDO $pdo): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            $have = array_map('strtolower', $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'marathon'")->fetchAll(PDO::FETCH_COLUMN));
            if (!in_array('bib_prefix', $have, true)) $pdo->exec("ALTER TABLE marathon ADD COLUMN bib_prefix VARCHAR(8) NOT NULL DEFAULT '#'");
            if (!in_array('bib_end', $have, true)) $pdo->exec('ALTER TABLE marathon ADD COLUMN bib_end INT UNSIGNED DEFAULT NULL');
        } catch (Throwable $e) {
        }
    }

    /** Text shown in front of the bib number for this event ("#" unless the organizer changed it). */
    function bib_prefix_for(PDO $pdo, int $eventId): string
    {
        static $cache = [];
        if ($eventId < 1) return '#';
        if (!array_key_exists($eventId, $cache)) {
            $cache[$eventId] = '#';
            try {
                bib_format_ensure($pdo);
                $q = $pdo->prepare('SELECT bib_prefix FROM marathon WHERE marathon_id = ?');
                $q->execute([$eventId]);
                $v = $q->fetchColumn();
                if ($v !== false && $v !== null) $cache[$eventId] = (string)$v;
            } catch (Throwable $e) {
            }
        }
        return $cache[$eventId];
    }

    /** Last allowed bib number of the event, or null when there is no limit. */
    function bib_end_for(PDO $pdo, int $eventId): ?int
    {
        try {
            bib_format_ensure($pdo);
            $q = $pdo->prepare('SELECT bib_end FROM marathon WHERE marathon_id = ?');
            $q->execute([$eventId]);
            $v = $q->fetchColumn();
            return $v !== false && $v !== null ? (int)$v : null;
        } catch (Throwable $e) {
            return null;
        }
    }
}
