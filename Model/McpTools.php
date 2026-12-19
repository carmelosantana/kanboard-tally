<?php
namespace Kanboard\Plugin\Tally\Model;

/** The handlers behind mcp-tools.json. A cost belongs to one account, and nobody else reaches it. */
final class McpTools extends McpBase
{
    private const FIELDS = ['name', 'amount', 'currency', 'cycle', 'renewal', 'notice'];

    public function handlers(): array
    {
        return [
            'listCosts' => $this->listCosts(...),
            'addCost' => $this->addCost(...),
            'updateCost' => $this->updateCost(...),
            'keepCost' => fn (array $args) => $this->decide($args, 'keep'),
            'undoKeep' => fn (array $args) => $this->decide($args, 'revert'),
            'cancelCost' => fn (array $args) => $this->decide($args, 'cancel'),
            'restoreCost' => fn (array $args) => $this->decide($args, 'restore'),
            'createReview' => $this->createReview(...),
        ];
    }

    private function listCosts(array $args): array
    {
        $this->caller();
        $data = $this->tallyRenewals->overview();
        $totals = [];
        foreach ($data['totals'] as $currency => $total) {
            $totals[$currency] = array_map(static fn ($amount) => Billing::format($amount, $currency), $total);
        }
        $status = $args['status'] ?? 'active';
        $rows = array_filter($data['renewals'], static fn ($row) => $status === 'all' || $row['cancelled'] === ($status === 'cancelled'));
        return ['account' => $this->userSession->getUsername(), 'today' => $data['today'], 'totals' => $totals]
            + $this->page($rows, $args, self::row(...));
    }

    private function addCost(array $args): array
    {
        $this->caller();
        $id = $this->tallyRenewals->add($this->data($args + ['notice' => 0]), $this->requestKey($args));
        return ['item' => $this->cost($id ?: $this->refuse('The cost was not added. An account can keep '.Renewals::LIMIT.' costs, cancelled ones included.'))];
    }

    private function updateCost(array $args): array
    {
        $this->caller();
        $cost = $this->cost($args['cost_id']);
        $data = $this->data($args + $cost);
        // settled() only knows that the last write was an edit, not that it was this one.
        if ($this->tallyRenewals->settled($cost['id'], $args['revision'], 'edit') && Billing::parse($data) === Billing::parse($this->data($cost))) {
            return ['item' => $cost];
        }
        $this->unchanged($cost, $args);
        return $this->change($cost, 'edit', $data);
    }

    private function createReview(array $args): array
    {
        $this->caller();
        $cost = $this->cost($args['cost_id']);
        if (!isset($this->tallyRenewals->projects()[$args['project_id']])) {
            $this->check(['project_id' => 'Use an active project where you are a member or manager and may add tasks.']);
        }
        return $this->decide($args, 'review', $args['project_id']);
    }

    private function decide(array $args, string $intent, int $project = 0): array
    {
        $this->caller();
        $cost = $this->cost($args['cost_id']);
        if ($this->tallyRenewals->settled($cost['id'], $args['revision'], $intent)) {
            return ['item' => $cost];
        }
        $this->unchanged($cost, $args);
        return $this->change($cost, $intent, [], $project);
    }

    private function unchanged(array $cost, array $args): void
    {
        if ($cost['revision'] !== $args['revision']) {
            $this->refuse('The cost has changed since that revision, so nothing was saved. Read the list again first.');
        }
    }

    private function change(array $cost, string $intent, array $data = [], int $project = 0): array
    {
        if (!$this->tallyRenewals->change($cost['id'], $cost['revision'], $intent, $data, $project)) {
            // Another write may have come first. If it did the same thing, that is the answer. A review that Kanboard
            // did not confirm also counts as settled, and an edit may have been a different one.
            $settled = $this->tallyRenewals->settled($cost['id'], $cost['revision'], $intent);
            if ($settled && !in_array($intent, ['edit', 'review'], true)) {
                return ['item' => $this->cost($cost['id'])];
            }
            if (!$settled || $intent === 'edit') {
                $this->unchanged($this->cost($cost['id']), $cost);
            }
            $this->refuse(match (true) {
                $cost['cancelled'] && $intent !== 'restore' => 'The cost is cancelled. Restore it first.',
                $intent === 'revert' && !$cost['can_undo_keep'] => 'Only the latest keep can be undone, before any other change.',
                $intent === 'review' && $cost['review_requested'] => 'A review was already requested for this renewal.',
                $intent === 'review' && $cost['review_day'] < $this->tallyRenewals->today() => 'The review day has passed. Keep or cancel the cost instead.',
                $intent === 'review' => 'Kanboard did not confirm the task. Check the project for it before trying again.',
                default => 'The cost was not changed. Read the list again first.',
            });
        }
        return ['item' => $this->cost($cost['id'])];
    }

    private function cost(int $id): array
    {
        return self::row(array_column($this->tallyRenewals->overview()['renewals'], null, 'id')[$id] ?? $this->deny());
    }

    /** The form's fields as the strings a form sends, once they are valid. */
    private function data(array $values): array
    {
        $data = [];
        foreach (self::FIELDS as $field) {
            $data[$field] = trim((string) $values[$field]);
        }
        if (!Billing::parse($data)) {
            $this->refuse('Check the values. name: 1 to 80 characters; amount: up to 9 digits with a decimal point, no more decimals than the '
                .'currency has; renewal: a real day as YYYY-MM-DD; notice: 0 to 365 days; currency: '.implode(', ', array_keys(Billing::CURRENCIES)));
        }
        return $data;
    }

    private static function row(array $row): array
    {
        return ['id' => $row['id'], 'name' => $row['name'], 'amount' => Billing::format($row['amount_minor'], $row['currency']),
            'currency' => $row['currency'], 'cycle' => $row['cycle'], 'renewal' => $row['renewal'], 'notice' => $row['notice'],
            'deadline' => $row['deadline'], 'review_day' => $row['review_day'], 'cancelled' => $row['cancelled'],
            'review_requested' => $row['review_requested'], 'task_id' => $row['task_id'],
            'can_undo_keep' => $row['previous_renewal'] !== null, 'revision' => $row['revision']];
    }
}
