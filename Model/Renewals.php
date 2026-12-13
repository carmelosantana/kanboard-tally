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

    public function owner(): int
    {
        $id = (int)$this->userSession->getId();
        return $id > 0 && $this->userModel->isActive($id) ? $id : 0;
    }

    private function zone(): DateTimeZone
    {
        return new DateTimeZone($this->timezoneModel->getCurrentTimezone());
    }

    public function today(?DateTimeImmutable $time = null): string
    {
        return ($time ?? new DateTimeImmutable())->setTimezone($this->zone())->format('Y-m-d');
    }

    public function overview(): array
    {
        $owner = $this->owner();
        $data = ['today'=>$this->today(), 'totals'=>[], 'renewals'=>[]];
        if (!$owner) {
            return $data;
        }
        $projects = $this->projectUserRoleModel->getActiveProjectsByUser($owner);
        $query = $this->db->getConnection()->prepare('SELECT c.*, r.cost_id, t.project_id, t.id AS task_id
            FROM tally_costs c LEFT JOIN tally_reviews r ON r.cost_id=c.id AND r.renewal=c.renewal
            LEFT JOIN tasks t ON t.id=r.task_id WHERE c.user_id=?
            ORDER BY c.cancelled, c.renewal, c.id LIMIT '.self::LIMIT);
        $query->execute([$owner]);
        $annual = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $cost) {
            $currency = $cost['currency'];
            if (!$cost['cancelled']) {
                $annual[$currency] = ($annual[$currency] ?? 0) + (int)$cost['amount_minor'] * Billing::CHARGES[$cost['cycle']];
            }
            $data['renewals'][] = [
                'id'=>(int)$cost['id'], 'name'=>$cost['name'], 'amount_minor'=>(int)$cost['amount_minor'],
                'currency'=>$currency, 'cycle'=>$cost['cycle'], 'renewal'=>$cost['renewal'], 'notice'=>(int)$cost['notice'],
                ...Billing::dates($cost['renewal'], $cost['notice']),
                'cancelled'=>(bool)$cost['cancelled'], 'review_requested'=>isset($cost['cost_id']),
                'task_id'=>isset($cost['project_id'], $projects[$cost['project_id']]) ? (int)$cost['task_id'] : null,
                'revision'=>(int)$cost['revision'],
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
        $pdo->beginTransaction();
        try {
            // Serialize the per-owner capacity check. SQLite serializes writers itself.
            if (DB_DRIVER !== 'sqlite') {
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
        if (!$owner || $id < 1 || $revision < 1) {
            return false;
        }
        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        try {
            $cancelled = in_array($intent, ['delete', 'restore'], true);
            $claim = $pdo->prepare('UPDATE tally_costs SET revision=revision+1
                WHERE id=? AND user_id=? AND revision=? AND cancelled=?');
            $claim->execute([$id, $owner, $revision, (int)$cancelled]);
            if ($claim->rowCount() !== 1) {
                return false;
            }
            $mine = fn () => $this->db->table('tally_costs')->eq('id', $id)->eq('user_id', $owner);
            $cost = $mine()->findOne();
            switch ($intent) {
                case 'keep':
                    $next = Billing::advance($cost['renewal'], $cost['cycle'], $cost['anchor_day'], $this->today());
                    $ok = strlen($next) === 10 && $mine()->update(['renewal'=>$next]);
                    break;
                case 'edit':
                    $fields = Billing::parse($data);
                    if (!$fields) {
                        return false;
                    }
                    if ($cost['renewal'] === $fields['renewal'] && $cost['cycle'] === $fields['cycle']) {
                        unset($fields['anchor_day']);
                    }
                    $ok = $mine()->update($fields);
                    break;
                case 'cancel':
                case 'restore':
                    $ok = $mine()->update(['cancelled'=>(int)($intent === 'cancel')]);
                    break;
                case 'delete':
                    $ok = $mine()->remove();
                    break;
                case 'review':
                    $ok = $this->review($cost, $project);
                    break;
                default:
                    return false;
            }
            if ($ok) {
                $this->db->closeTransaction();
            }
            return $ok;
        } finally {
            $this->db->cancelTransaction();
        }
    }

    private function review(array $cost, int $project): bool
    {
        $day = Billing::dates($cost['renewal'], $cost['notice'])['review_day'];
        $column = $this->destination($project, $cost['user_id']);
        $cycle = fn () => $this->db->table('tally_reviews')->eq('cost_id', $cost['id'])->eq('renewal', $cost['renewal']);
        if (!$column || $day < $this->today() || $cycle()->exists()) {
            return false;
        }
        // A synchronous task listener can commit the outer transaction before create returns.
        // Reserve this cycle first so even a partial commit prevents a second task.
        if (!$this->db->table('tally_reviews')->insert(['cost_id'=>$cost['id'], 'renewal'=>$cost['renewal']])) {
            return false;
        }
        $reference = 'tally-'.bin2hex(random_bytes(16));
        try {
            $this->taskCreationModel->create([
                'title'=>t('Review a renewal in Tally'), 'reference'=>$reference,
                'project_id'=>$project, 'column_id'=>$column, 'owner_id'=>(int)$cost['user_id'],
                'date_due'=>(new DateTimeImmutable($day.' 12:00', $this->zone()))->getTimestamp(),
            ]);
        } catch (\Throwable $e) {
            $this->db->cancelTransaction();
            $this->logger->warning('Tally review interrupted ('.$e::class.')');
        }
        $task = $this->db->table('tasks')->eq('project_id', $project)->eq('reference', $reference)->findOneColumn('id');
        return $task && $cycle()->update(['task_id'=>$task]) && $cycle()->eq('task_id', $task)->exists();
    }
}
