<?php
require_once __DIR__ . '/includes/bootstrap.php';
$me  = require_org();
$pdo = getDbConnection();
require_post();

$id = (int)($_POST['id'] ?? 0);
$ev = require_event($id);
$do = (string)($_POST['do'] ?? '');
$back = 'event_view.php?id=' . $id;

switch ($do) {
    case 'submit':
        if (!in_array($ev['status'], ['draft', 'needs_revision'], true)) { flash('This event cannot be submitted right now.', 'error'); break; }
        $cats = (int)$pdo->query("SELECT COUNT(*) FROM category WHERE marathon_id = $id")->fetchColumn();
        $missing = [];
        if (!$ev['poster_image']) $missing[] = 'a poster';
        if (mb_strlen((string)$ev['description']) < 30) $missing[] = 'a description';
        if (!$cats) $missing[] = 'at least one category';
        if (!$ev['contact_email'] && !$ev['contact_phone']) $missing[] = 'contact details';
        if ($missing) { flash('Before submitting, add ' . implode(', ', $missing) . '.', 'error'); redirect('event_form.php?id=' . $id); }
        $pdo->prepare("UPDATE marathon SET status = 'pending_review', submitted_at = NOW() WHERE marathon_id = ?")->execute([$id]);
        notify_admin_event_submitted($id, $ev['status'] === 'needs_revision');
        audit('event.submit', 'event', $id, $id, 'Submitted ' . $ev['marathon_name'] . ' for review');
        notify_me('event', 'Submitted for review: ' . $ev['marathon_name'], 'The Admin will approve it or ask for changes.', $id, $back);
        flash('Submitted for review. You will be notified when the Admin responds.');
        break;

    case 'withdraw':
        if ($ev['status'] !== 'pending_review') { flash('Only events under review can be withdrawn.', 'error'); break; }
        $pdo->prepare("UPDATE marathon SET status = 'draft' WHERE marathon_id = ?")->execute([$id]);
        audit('event.withdraw', 'event', $id, $id, 'Withdrew ' . $ev['marathon_name'] . ' from review');
        flash('Withdrawn. The event is a draft again.');
        break;

    case 'cancel':
        if ($ev['status'] !== 'published') { flash('Only published events can be cancelled.', 'error'); break; }
        $reason = post_str('reason', 300);
        $pdo->prepare("UPDATE marathon SET status = 'cancelled' WHERE marathon_id = ?")->execute([$id]);
        audit('event.cancel', 'event', $id, $id, 'Cancelled ' . $ev['marathon_name'] . ($reason ? ': ' . $reason : ''));
        flash('Event cancelled. Post an announcement and contact the Admin about refunds for paid runners.');
        break;

    case 'delete':
        $n = (int)$pdo->query("SELECT COUNT(*) FROM registration WHERE marathon_id = $id")->fetchColumn();
        if ($ev['status'] !== 'draft' || $n > 0) { flash('Only drafts without registrations can be deleted.', 'error'); break; }
        if ((int)$ev['organizer_id'] !== (int)$me['user_id']) { flash('Only the event owner can delete a draft.', 'error'); break; }
        audit('event.delete', 'event', $id, null, 'Deleted draft ' . $ev['marathon_name']);
        $pdo->prepare('DELETE FROM marathon WHERE marathon_id = ?')->execute([$id]);
        delete_upload($ev['poster_image']);
        flash('Draft deleted.');
        redirect('events.php');

    default:
        flash('Unknown action.', 'error');
}
redirect($back);