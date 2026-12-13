<?php
namespace Kanboard\Plugin\Tally\Model;

use DateTimeImmutable;
use DateTimeZone;
use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;
use PDO;

final class Renewals extends Base
{
    public const LIMIT = 500;
    private const INTENTS = ['keep', 'revert', 'edit', 'cancel', 'restore', 'delete', 'review'];
    private ?DateTimeImmutable $now = null;

    public function owner(): int
    {
        $id = (int)$this->userSession->getId();
        return $id > 0 && $this->userModel->isActive($id) ? $id : 0;
    }

    /** Pin the current time, for tests only. */
    public function freeze(?DateTimeImmutable $now): void
    {
        $this->now = $now;
    }

    private function zone(): DateTimeZone
    {
        return new DateTimeZone($this->timezoneModel->getCurrentTimezone());
    }

    public function today(?DateTimeImmutable $time = null): string
    {
        return ($time ?? $this->now ?? new DateTimeImmutable())->setTimezone($this->zone())->format('Y-m-d');
    }

    /**
     * Begin a transaction that may read before it writes. SQLite starts a deferred transaction as a reader, and a
     * reader that later writes can fail at once with SQLITE_BUSY instead of waiting, so take the write lock first.
     */
    public static function begin(PDO $pdo): void
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $pdo->exec('BEGIN IMMEDIATE');
        } else {
            $pdo->beginTransaction();
        }
    }

    public function overview(): array
    {
        $owner = $this->owner();
        $data = ['today'=>$this->today(), 'totals'=>[], 'renewals'=>[]];
        if (!$owner) {
            return $data;
        }
        $projects = $this->projectUserRoleModel->getActiveProjectsByUser($owner);
        $pdo = $this->db->getConnection();
        $query = $pdo->prepare('SELECT c.*, r.cost_id AS reserved, r.reference AS review_reference,
            t.project_id AS task_project, t.id AS task
            FROM tally_costs c LEFT JOIN tally_reviews r ON r.cost_id=c.id AND r.renewal=c.renewal
            LEFT JOIN tasks t ON t.id=r.task_id WHERE c.user_id=?
            ORDER BY c.cancelled, c.renewal, c.id LIMIT '.self::LIMIT);
        $query->execute([$owner]);
        // A request that stopped after creating its task but before linking it left the reference behind.
        $orphan = $pdo->prepare('SELECT id AS task, project_id AS task_project FROM tasks WHERE reference=? ORDER BY id');
        $annual = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $cost) {
            $currency = $cost['currency'];
            if (!$cost['cancelled']) {
                $annual[$currency] = ($annual[$currency] ?? 0) + (int)$cost['amount_minor'] * Billing::CHARGES[$cost['cycle']];
            }
            if (isset($cost['reserved']) && !isset($cost['task'])) {
                $orphan->execute([$cost['review_reference']]);
                $cost = ($orphan->fetch(PDO::FETCH_ASSOC) ?: []) + $cost;
                $orphan->closeCursor();
            }
            $data['renewals'][] = [
                'id'=>(int)$cost['id'], 'name'=>$cost['name'], 'amount_minor'=>(int)$cost['amount_minor'],
                'currency'=>$currency, 'cycle'=>$cost['cycle'], 'renewal'=>$cost['renewal'], 'notice'=>(int)$cost['notice'],
                ...Billing::dates($cost['renewal'], $cost['notice']),
                'cancelled'=>(bool)$cost['cancelled'], 'review_requested'=>isset($cost['reserved']),
                'task_id'=>isset($cost['task_project'], $projects[$cost['task_project']]) ? (int)$cost['task'] : null,
                'revision'=>(int)$cost['revision'], 'previous_renewal'=>$cost['previous_renewal'],
            ];
        }
        ksort($annual);
        foreach ($annual as $currency=>$value) {
            $data['totals'][$currency] = ['monthly'=>intdiv($value + 6, 12), 'yearly'=>$value];
        }
        return $data;
    }

    public function add(array $data, string $key): int
    {
        $owner = $this->owner();
        $fields = Billing::parse($data);
        if (!$owner || !$fields || !preg_match('/^[a-f0-9]{32}$/D', $key)) {
            return 0;
        }
        $pdo = $this->db->getConnection();
        self::begin($pdo);
        try {
            // Serialize the per-owner capacity check. On SQLite the immediate transaction already holds the write lock.
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
                $lock = $pdo->prepare('SELECT id FROM users WHERE id=? FOR UPDATE');
                $lock->execute([$owner]);
                $lock->closeCursor();
            }
            $mine = fn () => $this->db->table('tally_costs')->eq('user_id', $owner);
            $existing = (int)$mine()->eq('request_key', $key)->findOneColumn('id');
            if ($existing || $mine()->count() >= self::LIMIT) {
                return $existing;
            }
            $id = $this->db->table('tally_costs')->persist(['user_id'=>$owner, 'request_key'=>$key] + $fields);
            if ($id) {
                $pdo->commit();
            }
            return (int)$id;
        } finally {
            $this->db->cancelTransaction();
        }
    }

    /** The owner's own cost row, or null. */
    public function find(int $id): ?array
    {
        $owner = $this->owner();
        $cost = $owner && $id > 0 ? $this->db->table('tally_costs')->eq('id', $id)->eq('user_id', $owner)->findOne() : null;
        return $cost ?: null;
    }

    /** Whether a refused request asked for what the cost already shows, such as a second tap on Keep. */
    public function settled(int $id, int $revision, string $intent): bool
    {
        if (!$this->owner() || $id < 1) {
            return false;
        }
        $cost = $this->find($id);
        return match ($intent) {
            'delete'=>$cost === null,
            'cancel'=>$cost !== null && (int)$cost['cancelled'] === 1,
            'restore'=>$cost !== null && (int)$cost['cancelled'] === 0,
            'keep', 'revert', 'edit', 'review'=>$cost !== null && (int)$cost['revision'] === $revision + 1
                && $cost['last_intent'] === $intent
                && ($intent !== 'review' || $this->db->table('tally_reviews')->eq('cost_id', $id)
                    ->eq('renewal', $cost['renewal'])->exists()),
            default=>false,
        };
    }

    public function projects(): array
    {
        $owner = $this->owner();
        if (!$owner) {
            return [];
        }
        return array_filter($this->projectUserRoleModel->getActiveProjectsByUser($owner),
            fn ($id) => $this->destination($id, $owner) > 0, ARRAY_FILTER_USE_KEY);
    }

    private function destination(int $project, int $owner): int
    {
        if ($project < 1 || empty($this->projectModel->getById($project)['is_active'])
            || !in_array($this->projectUserRoleModel->getUserRole($project, $owner),
                [Role::PROJECT_MEMBER, Role::PROJECT_MANAGER], true)) {
            return 0;
        }
        $column = (int)$this->columnModel->getFirstColumnId($project);
        return $column && $this->helper->projectRole->canCreateTaskInColumn($project, $column) ? $column : 0;
    }

    public function change(int $id, int $revision, string $intent, array $data = [], int $project = 0): bool
    {
        $owner = $this->owner();
        $fields = $intent === 'edit' ? Billing::parse($data) : [];
        if (!$owner || $id < 1 || $revision < 1 || !in_array($intent, self::INTENTS, true) || $fields === null) {
            return false;
        }
        $pdo = $this->db->getConnection();
        self::begin($pdo);
        try {
            $cancelled = in_array($intent, ['delete', 'restore'], true);
            $claim = $pdo->prepare('UPDATE tally_costs SET revision=revision+1, last_intent=?
                WHERE id=? AND user_id=? AND revision=? AND cancelled=?');
            $claim->execute([$intent, $id, $owner, $revision, (int)$cancelled]);
            if ($claim->rowCount() !== 1) {
                return false;
            }
            $mine = fn () => $this->db->table('tally_costs')->eq('id', $id)->eq('user_id', $owner);
            $cost = $mine()->findOne();
            // Only the latest Keep can be undone. Any other change ends that chance.
            $clear = ['previous_renewal'=>null];
            $review = null;
            switch ($intent) {
                case 'keep':
                    $next = Billing::advance($cost['renewal'], $cost['cycle'], $cost['anchor_day'], $this->today());
                    $ok = strlen($next) === 10 && $mine()->update(['renewal'=>$next, 'previous_renewal'=>$cost['renewal']]);
                    break;
                case 'revert':
                    // Keep never changes the billing day, so the old date restores the cycle exactly.
                    $ok = $cost['previous_renewal'] !== null
                        && $mine()->update(['renewal'=>$cost['previous_renewal']] + $clear);
                    break;
                case 'edit':
                    if ($cost['renewal'] === $fields['renewal'] && $cost['cycle'] === $fields['cycle']) {
                        unset($fields['anchor_day']);
                    }
                    $ok = $mine()->update($fields + $clear);
                    break;
                case 'cancel':
                case 'restore':
                    $ok = $mine()->update(['cancelled'=>(int)($intent === 'cancel')] + $clear);
                    break;
                case 'delete':
                    $ok = $mine()->remove();
                    break;
                default:
                    $review = $this->reserve($cost, $project);
                    $ok = $review !== null && $mine()->update($clear);
            }
            if (!$ok) {
                return false;
            }
            $this->db->closeTransaction();
        } finally {
            $this->db->cancelTransaction();
        }
        return $review === null || $this->createReview($cost, $project, ...$review);
    }

    /** Reserve this cost's current cycle under a random reference: [column, reference], or null when not eligible. */
    private function reserve(array $cost, int $project): ?array
    {
        $day = Billing::dates($cost['renewal'], $cost['notice'])['review_day'];
        $column = $this->destination($project, (int)$cost['user_id']);
        $cycle = $this->db->table('tally_reviews')->eq('cost_id', $cost['id'])->eq('renewal', $cost['renewal']);
        if (!$column || $day < $this->today() || $cycle->exists()) {
            return null;
        }
        $reference = 'tally-'.bin2hex(random_bytes(16));
        $saved = $this->db->table('tally_reviews')->insert([
            'cost_id'=>$cost['id'], 'renewal'=>$cost['renewal'], 'reference'=>$reference,
        ]);
        return $saved ? [$column, $reference] : null;
    }

    /**
     * Create the native task after the reservation and revision are committed, so notifications, webhooks and
     * automatic actions never run while Tally holds a lock. The reservation already blocks a second task.
     */
    private function createReview(array $cost, int $project, int $column, string $reference): bool
    {
        $day = Billing::dates($cost['renewal'], $cost['notice'])['review_day'];
        $zone = $this->zone();
        $due = new DateTimeImmutable($day.' 12:00', $zone);
        if ($due <= ($this->now ?? new DateTimeImmutable())) {
            // Requested on the review day after noon: due at the end of that day rather than already overdue.
            $due = new DateTimeImmutable($day.' 23:59:59', $zone);
        }
        $title = t('Review a renewal in Tally');
        $owner = (int)$cost['user_id'];
        $before = (int)$this->db->table('tasks')->desc('id')->findOneColumn('id');
        $created = 0;
        $failed = false;
        try {
            $created = (int)$this->taskCreationModel->create([
                'title'=>$title, 'reference'=>$reference,
                'project_id'=>$project, 'column_id'=>$column,
                'owner_id'=>$owner, 'date_due'=>$due->getTimestamp(),
            ]);
        } catch (\Throwable $e) {
            $failed = true;
            $this->logger->warning('Tally review interrupted ('.$e::class.')');
        }
        // Count only committed work: discard anything a listener left open.
        $this->db->cancelTransaction();
        $reservation = fn () => $this->db->table('tally_reviews')->eq('cost_id', $cost['id'])
            ->eq('renewal', $cost['renewal'])->eq('reference', $reference);
        // Trust the returned ID first: a listener may have moved the task or rewritten its reference.
        $task = $created > $before
            ? (int)$this->db->table('tasks')->eq('id', $created)->eq('owner_id', $owner)->findOneColumn('id') : 0;
        if (!$task) {
            $task = (int)$this->db->table('tasks')->eq('reference', $reference)->asc('id')->findOneColumn('id');
        }
        if (!$task) {
            // An interrupted creation may still have saved a task under another reference. Keep the
            // cycle reserved then, so a retry can never add a second task.
            if ($failed && $this->db->table('tasks')->gt('id', $before)->eq('owner_id', $owner)->eq('title', $title)->exists()) {
                return false;
            }
            // No task exists for the cycle: release it for another try.
            $reservation()->isNull('task_id')->remove();
            return false;
        }
        return $reservation()->isNull('task_id')->update(['task_id'=>$task])
            && $reservation()->eq('task_id', $task)->exists();
    }
}
