<?php
namespace Kanboard\Plugin\Tally\Test;

require_once __DIR__.'/McpTestCase.php';

use DateTimeImmutable;
use Kanboard\Core\Security\Role;

final class McpToolsTest extends McpTestCase
{
    private const TABLES = ['tally_costs', 'tally_reviews', 'tasks'];
    private const CLUB = ['name' => 'Paper club', 'amount' => '10.09', 'currency' => 'USD', 'cycle' => 'monthly', 'renewal' => '2032-01-31', 'notice' => 7];
    private int $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signIn('owner', 'America/New_York');
        $this->id = $this->add()['id'];
    }

    private function add(array $values = []): array
    {
        return $this->call('addCost', $values + self::CLUB)['item'];
    }

    private function cost(?int $id = null): array
    {
        return array_column($this->call('listCosts', ['status' => 'all', 'limit' => 50])['items'], null, 'id')[$id ?? $this->id];
    }

    /** A write with the revision the cost has now. */
    private function write(string $handler, array $args = []): array
    {
        return $this->call($handler, $args + ['cost_id' => $this->id, 'revision' => $this->cost()['revision']])['item'];
    }

    private function project(string $role): int
    {
        $project = (int) $this->container['projectModel']->create(['name' => 'Home '.$role]);
        if ($role !== '') {
            $this->container['projectUserRoleModel']->addUser($project, $this->users['owner'], $role);
        }
        $this->container['memoryCache']->flush();
        return $project;
    }

    /** Catches: a minor-unit amount, a lost default, and a repeated request_key that adds a second cost. */
    public function testAddReturnsTheCostOnce(): void
    {
        self::assertSame(['id' => $this->id] + self::CLUB + ['deadline' => '2032-01-24', 'review_day' => '2032-01-23', 'cancelled' => false,
            'review_requested' => false, 'task_id' => null, 'can_undo_keep' => false, 'revision' => 1], $this->cost());
        $args = ['name' => ' Gym ', 'request_key' => 'gym'] + array_diff_key(self::CLUB, ['notice' => 1]);
        $gym = $this->call('addCost', $args);
        self::assertSame(['Gym', 0], [$gym['item']['name'], $gym['item']['notice']]);
        self::assertSame($gym, $this->call('addCost', $args));
        self::assertSame(2, $this->container['db']->table('tally_costs')->count());
    }

    /** Catches: rounding, and a currency's digits read wrong. */
    public function testAmountsReadBackAsSent(): void
    {
        foreach ([['12.99', 'USD'], ['900', 'JPY'], ['1.250', 'KWD'], ['0.05', 'EUR'], ['999999999.99', 'USD']] as [$amount, $currency]) {
            self::assertSame([$amount, $currency], array_values(array_intersect_key($this->add(['amount' => $amount, 'currency' => $currency]), ['amount' => 1, 'currency' => 1])));
        }
        $before = $this->rows(...self::TABLES);
        foreach ([['amount' => '900.50', 'currency' => 'JPY'], ['amount' => '9,99'], ['amount' => '-1'], ['currency' => 'ZZZ'], ['name' => ' '],
            ['renewal' => '2032-02-30'], ['notice' => 366], ['cycle' => 'daily']] as $bad) {
            self::assertInvalid(fn () => $this->add($bad), 'decimal point');
            self::assertInvalid(fn () => $this->write('updateCost', $bad), 'KWD');
        }
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: totals of one page, of cancelled costs or in minor units, and a status filter that does not filter. */
    public function testListFiltersAndTotals(): void
    {
        $old = $this->add(['name' => 'Old']);
        $this->call('cancelCost', ['cost_id' => $old['id'], 'revision' => 1]);
        $this->add(['name' => 'Cloud', 'amount' => '120', 'cycle' => 'yearly', 'renewal' => '2032-03-01']);
        $this->add(['name' => 'Manga', 'amount' => '500', 'currency' => 'JPY', 'renewal' => '2032-03-02']);
        $list = $this->call('listCosts', ['limit' => 1]);
        self::assertSame(['owner', $this->container['tallyRenewals']->today(), 1], [$list['account'], $list['today'], $list['next_offset']]);
        self::assertSame(['JPY' => ['monthly' => '500', 'yearly' => '6000'], 'USD' => ['monthly' => '20.09', 'yearly' => '241.08']], $list['totals']);
        $names = fn (array $args) => array_column($this->call('listCosts', $args)['items'], 'name');
        self::assertSame(['Paper club', 'Cloud', 'Manga'], $names([]));
        self::assertSame(['Old'], $names(['status' => 'cancelled']));
        self::assertSame(['Paper club', 'Cloud', 'Manga', 'Old'], $names(['status' => 'all']));
    }

    /** Catches: an update that resets what was left out. */
    public function testUpdateMerges(): void
    {
        $before = $this->cost();
        self::assertSame(array_replace($before, ['amount' => '11.00', 'revision' => 2]), $this->write('updateCost', ['amount' => '11']));
        self::assertSame(array_replace($before, ['amount' => '11.00', 'notice' => 0, 'deadline' => '2032-01-31', 'review_day' => '2032-01-30', 'revision' => 3]),
            $this->write('updateCost', ['notice' => 0]));
    }

    /** Catches: an undo that keeps the new date, or works after another change. */
    public function testKeepAndUndo(): void
    {
        $kept = $this->write('keepCost');
        self::assertSame(['2032-02-29', true], [$kept['renewal'], $kept['can_undo_keep']]);
        $undone = $this->write('undoKeep');
        self::assertSame(['2032-01-31', false], [$undone['renewal'], $undone['can_undo_keep']]);
        $this->write('keepCost');
        $this->write('updateCost', ['name' => 'Club']);
        self::assertInvalid(fn () => $this->write('undoKeep'), 'latest keep');
        self::assertTrue($this->write('cancelCost')['cancelled']);
        foreach (['keepCost', 'updateCost', 'undoKeep'] as $handler) {
            self::assertInvalid(fn () => $this->write($handler, ['name' => 'X']), 'Restore it first');
        }
        self::assertFalse($this->write('restoreCost')['cancelled']);
    }

    /** Catches: a repeated call that acts twice, a stale one that writes, or one reported as saved when it was not. */
    public function testRepeatsAreSuccessesAndStaleWritesAreRefused(): void
    {
        $at = fn (int $revision) => ['cost_id' => $this->id, 'revision' => $revision];
        self::assertSame($this->call('keepCost', $at(1)), $this->call('keepCost', $at(1)));
        self::assertSame($this->call('undoKeep', $at(2)), $this->call('undoKeep', $at(2)));
        $edit = $at(3) + ['name' => 'Club'];
        self::assertSame($this->call('updateCost', $edit), $this->call('updateCost', $edit));
        self::assertSame(4, $this->cost()['revision']);
        $before = $this->rows(...self::TABLES);
        self::assertInvalid(fn () => $this->call('updateCost', $at(3) + ['name' => 'Other']), 'changed since');
        foreach (['keepCost', 'undoKeep', 'cancelCost'] as $handler) {
            foreach ([1, 3, 5] as $revision) {
                self::assertInvalid(fn () => $this->call($handler, $at($revision)), 'changed since');
            }
        }
        self::assertInvalid(fn () => $this->call('createReview', $at(3) + ['project_id' => $this->project(Role::PROJECT_MEMBER)]), 'changed since');
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: a repeated edit refused because it was sent as "11" and reads back as "11.00". */
    public function testARepeatedEditMayWriteTheAmountItsOwnWay(): void
    {
        $edit = ['cost_id' => $this->id, 'revision' => 1, 'amount' => '11'];
        self::assertSame($this->call('updateCost', $edit), $this->call('updateCost', $edit));
        self::assertInvalid(fn () => $this->call('updateCost', ['amount' => '11.01'] + $edit), 'changed since');
    }

    /** Catches: a wrong reason when another write lands between the tool's read and its own write. */
    public function testALosingWriteSaysTheCostChanged(): void
    {
        $project = ['project_id' => $this->project(Role::PROJECT_MEMBER)];
        $this->during(fn ($real) => $real->change($this->id, 1, 'keep'));
        self::assertInvalid(fn () => $this->write('createReview', $project), 'changed since');
        self::assertSame(0, $this->container['db']->table('tasks')->count());

        $this->write('cancelCost');
        $this->during(fn ($real) => $real->change($this->id, 3, 'restore'));
        self::assertFalse($this->write('restoreCost')['cancelled'], 'Someone else restored it, which is what was asked');
    }

    /** Runs $other right before the next write reaches the model. */
    private function during(callable $other): void
    {
        $real = $this->container['tallyRenewals'];
        unset($this->container['tallyRenewals']);
        $this->container['tallyRenewals'] = new class($real, $other) {
            public function __construct(private object $real, private $other)
            {
            }

            public function __call(string $name, array $args): mixed
            {
                if ($name === 'change' && $this->other !== null) {
                    ($this->other)($this->real);
                    $this->other = null;
                }
                return $this->real->$name(...$args);
            }
        };
    }

    /** Catches: a second task for one renewal, and a title that tells the project about the cost. */
    public function testReviewAddsOneTaskWithoutTheCost(): void
    {
        $project = ['project_id' => $this->project(Role::PROJECT_MEMBER)];
        $args = ['cost_id' => $this->id, 'revision' => 1] + $project;
        $result = $this->call('createReview', $args);
        self::assertSame($result, $this->call('createReview', $args));
        self::assertTrue($result['item']['review_requested']);
        $task = $this->container['taskFinderModel']->getById($result['item']['task_id']);
        self::assertSame([$project['project_id'], $this->users['owner'], '2032-01-23'], [(int) $task['project_id'], (int) $task['owner_id'], date('Y-m-d', $task['date_due'])]);
        self::assertStringNotContainsString('Paper', json_encode($task));
        self::assertStringNotContainsString('10.09', json_encode($task));
        self::assertInvalid(fn () => $this->write('createReview', $project), 'already');
        self::assertSame(1, $this->container['db']->table('tasks')->count());

        $this->write('keepCost');
        $this->container['tallyRenewals']->freeze(new DateTimeImmutable('2032-02-25'));
        self::assertInvalid(fn () => $this->write('createReview', $project), 'review day has passed');
    }

    /** Catches: a task in a project where the owner may not add one. Every refused project gets the same answer. */
    public function testReviewNeedsAProjectTheOwnerMayAddTasksTo(): void
    {
        $custom = $this->project('');
        $this->container['projectRoleModel']->create($custom, 'helper');
        $this->container['projectUserRoleModel']->addUser($custom, $this->users['owner'], 'helper');
        $closed = $this->project(Role::PROJECT_MANAGER);
        $this->container['projectModel']->disable($closed);
        $before = $this->rows(...self::TABLES);
        foreach ([$this->project(Role::PROJECT_VIEWER), $this->project(''), $custom, $closed, 99999] as $project) {
            self::assertInvalid(fn () => $this->write('createReview', ['project_id' => $project]), 'project_id: Use an active project');
        }
        self::assertSame($before, $this->rows(...self::TABLES));
        self::assertNotNull($this->write('createReview', ['project_id' => $this->project(Role::PROJECT_MANAGER)])['task_id']);
    }

    /** Catches: a task id from a project the owner has left. */
    public function testTaskIdIsHiddenAfterLeavingTheProject(): void
    {
        $project = $this->project(Role::PROJECT_MEMBER);
        $this->write('createReview', ['project_id' => $project]);
        $this->container['projectUserRoleModel']->removeUser($project, $this->users['owner']);
        $this->container['memoryCache']->flush();
        self::assertSame([true, null], [$this->cost()['review_requested'], $this->cost()['task_id']]);
    }

    /** Catches: a lookup by id alone, or an exception for app admins. An agent account is one more such account. */
    public function testOtherAccountsAreDeniedAndSeeNothing(): void
    {
        $project = $this->project(Role::PROJECT_MEMBER);
        $before = $this->rows(...self::TABLES);
        foreach (['other', 'admin'] as $name) {
            $this->container['projectUserRoleModel']->addUser($project, $this->signIn($name), Role::PROJECT_MANAGER);
            $list = $this->call('listCosts', ['status' => 'all']);
            self::assertSame([$name, [], []], [$list['account'], $list['totals'], $list['items']]);
            foreach (['updateCost', 'keepCost', 'undoKeep', 'cancelCost', 'restoreCost', 'createReview'] as $handler) {
                foreach ([$this->id, 99999] as $id) {
                    self::assertDenied(fn () => $this->call($handler, ['cost_id' => $id, 'revision' => 1, 'project_id' => $project] + self::CLUB), $handler);
                }
            }
        }
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: a full list reported as added. */
    public function testTheLimitOf500CostsIsExplained(): void
    {
        $row = array_diff_key($this->container['db']->table('tally_costs')->findOne(), ['id' => 1]);
        foreach (range(2, 500) as $n) {
            $this->container['db']->table('tally_costs')->insert(['request_key' => str_pad((string) $n, 32, '0', STR_PAD_LEFT)] + $row);
        }
        self::assertInvalid(fn () => $this->add(), '500');
    }

    public function testListIsPagedAndWritesNothing(): void
    {
        foreach (range(2, 51) as $n) {
            $this->add(['name' => "Cost $n"]);
        }
        $before = $this->rows(...self::TABLES);
        self::assertPagesOf51(fn (array $args) => $this->call('listCosts', $args));
        self::assertSame($before, $this->rows(...self::TABLES));
    }
}
