<?php
namespace Kanboard\Plugin\Tally\Test;

require_once __DIR__.'/TallyTestCase.php';

use DateTimeImmutable;
use DateTimeZone;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Security\Role;
use Kanboard\Model\ColumnRestrictionModel;
use Kanboard\Plugin\Tally\Api\Procedure;
use Kanboard\Plugin\Tally\Controller\TallyController;
use Kanboard\Plugin\Tally\Model\Billing;
use Kanboard\Plugin\Tally\Model\Renewals;
use Kanboard\Plugin\Tally\Plugin;
use PDO;
use PDOException;

final class RenewalsTest extends TallyTestCase
{
    private function clockAt(string $time, string $zone = 'America/New_York'): void
    {
        $this->model->freeze(new DateTimeImmutable($time, new DateTimeZone($zone)));
    }

    private function dueOf(int $id): int
    {
        $task = $this->rowById($id)['task_id'];
        self::assertGreaterThan(0, (int)$task);
        return (int)$this->container['db']->table('tasks')->eq('id', $task)->findOneColumn('date_due');
    }

    public function testMetadataAndInput(): void
    {
        $json = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true);
        self::assertSame($json['version'], (new Plugin($this->container))->getPluginVersion());
        self::assertSame(['Harbor','Switchboard','McpServer'], array_column($json['recommends'],'plugin'));
        foreach (['-5', '1e4', '0.001', '3.', '1234567890', '1,000', '9,99', '1.000,50', '9 .99', [], '', ' '] as $input) {
            self::assertSame(0, $this->add(['amount'=>$input]));
        }
        foreach (['name'=>' ', 'notice'=>'366', 'renewal'=>'2032-02-30', 'currency'=>'ZZZ', 'cycle'=>'daily'] as $k=>$v) {
            self::assertSame(0, $this->add([$k=>$v]));
        }
        self::assertSame(0, $this->add(['currency'=>'JPY','amount'=>'1.5']));
        self::assertSame(0, $this->add(['currency'=>'KWD','amount'=>'1.2501']));
        self::assertSame(0, $this->model->add(self::COST, 'bad'));
        self::assertSame('123456789.005', Billing::format(123456789005, 'KWD'));
        self::assertSame('40', Billing::format(40, 'JPY'));
    }

    public function testAmountIsTrimmedAndAcceptsZeroPaddedFractions(): void
    {
        foreach ([[' 9.99 ','USD',999], ["\t900.00\n",'JPY',900], ['900.0','JPY',900], ['1.250','KWD',1250],
            ['9.990','USD',999], ['0.00','JPY',0]] as [$amount, $currency, $minor]) {
            $parsed = Billing::parse(['amount'=>$amount, 'currency'=>$currency] + self::COST);
            self::assertSame($minor, $parsed['amount_minor'] ?? null, $currency.' '.json_encode($amount));
        }
    }

    public function testRoundingPerCurrencyAndOrdering(): void
    {
        foreach ([1,2] as $i) {
            $this->add(['cycle'=>'yearly','amount'=>'0.05']);
        }
        $this->add(['cycle'=>'weekly','currency'=>'JPY','amount'=>'100']);
        $this->add(['cycle'=>'quarterly','currency'=>'KWD','amount'=>'1.234','renewal'=>'2031-12-01']);
        $data = $this->model->overview();
        self::assertSame('KWD', $data['renewals'][0]['currency']);
        self::assertSame(['monthly'=>1,'yearly'=>10], $data['totals']['USD']);
        self::assertSame(['monthly'=>433,'yearly'=>5200], $data['totals']['JPY']);
        self::assertSame(['monthly'=>411,'yearly'=>4936], $data['totals']['KWD']);
    }

    public function testAnchorsAndLocalDates(): void
    {
        self::assertSame('2026-03-08', $this->model->today(new DateTimeImmutable('2026-03-09T03:59:59Z')));
        self::assertSame('2026-03-09', $this->model->today(new DateTimeImmutable('2026-03-09T04:00:00Z')));
        self::assertSame('2032-02-29', Billing::advance('2028-02-29','yearly',29,'2031-04-01'));
        self::assertSame('2027-01-07', Billing::advance('2026-12-31','weekly',31,'2026-12-31'));
        self::assertSame('2027-04-30', Billing::advance('2027-01-31','quarterly',31,'2026-12-31'));
        $key = bin2hex(random_bytes(16));
        $id = $this->model->add(self::COST, $key);
        self::assertGreaterThan(0, $id);
        self::assertSame($id, $this->model->add(self::COST, $key));
        self::assertCount(1, $this->model->overview()['renewals']);
        self::assertTrue($this->model->change($id,1,'keep'));
        self::assertFalse($this->model->change($id,1,'keep'));
        self::assertSame('2032-02-29', $this->row()['renewal']);
        self::assertTrue($this->model->change($id,2,'edit',['renewal'=>'2032-02-29','amount'=>'2'] + self::COST));
        self::assertTrue($this->model->change($id,3,'keep'));
        self::assertSame('2032-03-31', $this->row()['renewal']);
        self::assertSame(200, $this->row()['amount_minor']);
    }

    public function testUndoRestoresTheRenewalAndKeepsTheBillingDay(): void
    {
        $id = $this->add();
        self::assertNull($this->row()['previous_renewal']);
        self::assertFalse($this->model->change($id,1,'revert'));
        self::assertTrue($this->model->change($id,1,'keep'));
        self::assertTrue($this->model->change($id,2,'keep'));
        self::assertSame(['2032-03-31','2032-02-29'], [$this->row()['renewal'], $this->row()['previous_renewal']]);
        self::assertFalse($this->model->change($id,2,'revert'));
        self::assertTrue($this->model->change($id,3,'revert'));
        self::assertSame(['2032-02-29',null], [$this->row()['renewal'], $this->row()['previous_renewal']]);
        self::assertFalse($this->model->change($id,4,'revert'));
        // The 31st survives an undo, so the next Keep lands on March 31 again.
        self::assertTrue($this->model->change($id,4,'keep'));
        self::assertSame('2032-03-31', $this->row()['renewal']);
        // Editing the date back instead resets the billing day to the 29th.
        self::assertTrue($this->model->change($id,5,'edit',['renewal'=>'2032-02-29'] + self::COST));
        self::assertTrue($this->model->change($id,6,'keep'));
        self::assertSame('2032-03-29', $this->row()['renewal']);
        foreach ([['cancel','restore'], ['edit'], ['review']] as $then) {
            $revision = $this->row()['revision'];
            self::assertTrue($this->model->change($id,$revision,'keep'));
            foreach ($then as $i=>$intent) {
                self::assertTrue($this->model->change($id,$revision+1+$i,$intent,self::COST,
                    $intent === 'review' ? $this->project() : 0), $intent);
            }
            self::assertNull($this->row()['previous_renewal'], implode('+', $then));
            self::assertFalse($this->model->change($id,$revision+1+count($then),'revert'), implode('+', $then));
        }
    }

    public function testUndoRestoresTheReviewLinkOfThatCycle(): void
    {
        $id = $this->add();
        self::assertTrue($this->model->change($id,1,'review',[],$this->project()));
        $task = $this->row()['task_id'];
        self::assertTrue($this->model->change($id,2,'keep'));
        self::assertNull($this->row()['task_id']);
        self::assertTrue($this->model->change($id,3,'revert'));
        self::assertSame($task, $this->row()['task_id']);
    }

    public function testKeepSkipsSeveralElapsedCycles(): void
    {
        $this->clockAt('2032-06-15 12:00');
        $monthly = $this->add(['renewal'=>'2032-01-31']);
        $quarterly = $this->add(['cycle'=>'quarterly', 'renewal'=>'2031-11-30']);
        $weekly = $this->add(['cycle'=>'weekly', 'renewal'=>'2032-05-01']);
        self::assertSame('2032-06-15', $this->model->overview()['today']);
        foreach ([$monthly=>'2032-06-30', $quarterly=>'2032-08-30', $weekly=>'2032-06-19'] as $id=>$next) {
            self::assertTrue($this->model->change($id,1,'keep'));
            self::assertSame($next, $this->rowById($id)['renewal']);
        }
        self::assertTrue($this->model->change($monthly,2,'keep'));
        self::assertSame('2032-07-31', $this->rowById($monthly)['renewal']);
    }

    public function testNoticeLongerThanAWeeklyCycle(): void
    {
        $this->clockAt('2032-01-20 09:00');
        $project = $this->project();
        $id = $this->add(['cycle'=>'weekly', 'renewal'=>'2032-01-27', 'notice'=>'10']);
        self::assertSame(['2032-01-17','2032-01-16'], [$this->row()['deadline'], $this->row()['review_day']]);
        self::assertFalse($this->model->change($id,1,'review',[],$project));
        self::assertTrue($this->model->change($id,1,'keep'));
        self::assertSame(['2032-02-03','2032-01-24','2032-01-23'],
            [$this->row()['renewal'], $this->row()['deadline'], $this->row()['review_day']]);
        self::assertTrue($this->model->change($id,2,'review',[],$project));
        self::assertSame(strtotime('2032-01-23 12:00:00 America/New_York'), $this->dueOf($id));
    }

    public function testReviewRequestedOnTheReviewDayIsNeverOverdue(): void
    {
        $project = $this->project();
        [$morning, $noon, $late] = [$this->add(), $this->add(['name'=>'Noon']), $this->add(['name'=>'Late'])];
        $this->clockAt('2032-01-23 11:59:59');
        self::assertSame('2032-01-23', $this->row()['review_day']);
        self::assertTrue($this->model->change($morning,1,'review',[],$project));
        self::assertSame(strtotime('2032-01-23 12:00:00 America/New_York'), $this->dueOf($morning));
        $this->clockAt('2032-01-23 12:00:00');
        self::assertTrue($this->model->change($noon,1,'review',[],$project));
        $end = strtotime('2032-01-23 23:59:59 America/New_York');
        self::assertSame($end, $this->dueOf($noon));
        $this->clockAt('2032-01-23 23:59:58');
        self::assertTrue($this->model->change($late,1,'review',[],$project));
        self::assertSame($end, $this->dueOf($late));
        $this->clockAt('2032-01-24 00:00:00');
        self::assertFalse($this->model->change($this->add(['name'=>'Next day']),1,'review',[],$project));
    }

    public function testUserWithoutTimezoneUsesTheInstanceZone(): void
    {
        $this->container['configModel']->save(['application_timezone'=>'Asia/Tokyo']);
        $this->container['memoryCache']->flush();
        $this->owner = $this->login('drifter', Role::APP_USER, '');
        self::assertSame('2032-01-23', $this->model->today(new DateTimeImmutable('2032-01-22T15:30:00Z')));
        $this->model->freeze(new DateTimeImmutable('2032-01-22T15:30:00Z'));
        $id = $this->add();
        self::assertTrue($this->model->change($id,1,'review',[],$this->project()));
        self::assertSame(strtotime('2032-01-23 12:00:00 Asia/Tokyo'), $this->dueOf($id));
    }

    public function testSqliteBeginTakesTheWriteLockUpFront(): void
    {
        $pdo = $this->container['db']->getConnection();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            Renewals::begin($pdo);
            self::assertTrue($pdo->inTransaction());
            $pdo->rollBack();
            return;
        }
        $file = tempnam(sys_get_temp_dir(), 'tally-lock-');
        try {
            [$first, $second] = [new PDO('sqlite:'.$file), new PDO('sqlite:'.$file, null, null, [PDO::ATTR_TIMEOUT=>0])];
            foreach ([$first, $second] as $connection) {
                $connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            }
            $first->exec('CREATE TABLE t (a INTEGER)');
            // A deferred begin holds no lock, so two double-submitted adds could both read first.
            $first->beginTransaction();
            $second->exec('BEGIN IMMEDIATE');
            $second->rollBack();
            $first->rollBack();
            Renewals::begin($first);
            self::assertTrue($first->inTransaction());
            try {
                $second->exec('BEGIN IMMEDIATE');
                self::fail('The second writer should wait for the first');
            } catch (PDOException $e) {
                self::assertStringContainsString('locked', $e->getMessage());
            }
            $first->rollBack();
        } finally {
            $first = $second = null;
            unlink($file);
        }
    }

    public function testCancellationRestoreAndDelete(): void
    {
        $id = $this->add();
        self::assertFalse($this->model->change($id,1,'delete'));
        self::assertTrue($this->model->change($id,1,'cancel'));
        self::assertSame([], $this->model->overview()['totals']);
        self::assertTrue($this->row()['cancelled']);
        self::assertFalse($this->model->change($id,2,'keep'));
        self::assertFalse($this->model->change($id,2,'review',[], $this->project()));
        self::assertTrue($this->model->change($id,2,'restore'));
        self::assertSame(['monthly'=>1009,'yearly'=>12108], $this->model->overview()['totals']['USD']);
        self::assertTrue($this->model->change($id,3,'cancel'));
        self::assertTrue($this->model->change($id,4,'delete'));
        self::assertSame([], $this->model->overview()['renewals']);
    }

    public function testSettledRecognisesARepeatedDecision(): void
    {
        $id = $this->add();
        self::assertTrue($this->model->change($id,1,'keep'));
        self::assertTrue($this->model->settled($id,1,'keep'));
        self::assertFalse($this->model->settled($id,1,'cancel'));
        self::assertTrue($this->model->change($id,2,'edit',self::COST));
        self::assertFalse($this->model->settled($id,1,'keep'));
        self::assertTrue($this->model->change($id,3,'cancel'));
        self::assertTrue($this->model->settled($id,3,'cancel'));
        self::assertTrue($this->model->settled($id,1,'cancel'));
        self::assertTrue($this->model->change($id,4,'delete'));
        self::assertTrue($this->model->settled($id,4,'delete'));
        $other = $this->add();
        self::assertFalse($this->model->change($other,1,'review',[],0));
        self::assertFalse($this->model->settled($other,1,'review'));
    }

    public function testReviewIsGenericDatedAndUniqueAcrossEdits(): void
    {
        $project = $this->project();
        $id = $this->add();
        self::assertSame('2032-01-24', $this->row()['deadline']);
        self::assertSame('2032-01-23', $this->row()['review_day']);
        self::assertTrue($this->model->change($id,1,'review',[],$project));
        $task = $this->container['db']->table('tasks')->findOne();
        self::assertSame('Review a renewal in Tally', $task['title']);
        self::assertEmpty($task['description']);
        self::assertSame($this->owner, (int)$task['owner_id']);
        self::assertSame(strtotime('2032-01-23 12:00:00 America/New_York'), (int)$task['date_due']);
        self::assertSame((int)$task['id'], $this->row()['task_id']);
        self::assertFalse($this->model->change($id,1,'review',[],$project));
        self::assertFalse($this->model->change($id,2,'review',[],$project));
        self::assertTrue($this->model->change($id,2,'keep'));
        self::assertNull($this->row()['task_id']);
        self::assertTrue($this->model->change($id,3,'review',[],$project));
        self::assertTrue($this->model->change($id,4,'edit',self::COST));
        self::assertFalse($this->model->change($id,5,'review',[],$project));
        self::assertSame(2, $this->container['db']->table('tasks')->count());
        $this->container['projectModel']->remove($project);
        self::assertNull($this->row()['task_id']);
        self::assertTrue($this->row()['review_requested']);
        self::assertSame('Paper club', $this->row()['name']);
    }

    public function testProjectAndTimeBoundaries(): void
    {
        $id = $this->add();
        $project = $this->project();
        $roles = $this->container['projectUserRoleModel'];
        $roles->changeUserRole($project,$this->owner,Role::PROJECT_VIEWER);
        self::assertSame([], $this->model->projects());
        self::assertFalse($this->model->change($id,1,'review',[],$project));
        $roles->removeUser($project,$this->owner);
        self::assertFalse($this->model->change($id,1,'review',[],$project));
        $roles->addUser($project,$this->owner,Role::PROJECT_MEMBER);
        self::assertTrue($this->model->change($id,1,'review',[],$project));
        $roles->removeUser($project,$this->owner);
        self::assertNull($this->row()['task_id']);
        $roles->addUser($project,$this->owner,Role::PROJECT_MEMBER);
        $late = $this->add(['renewal'=>$this->model->today(), 'notice'=>'0']);
        self::assertFalse($this->model->change($late,1,'review',[],$project));
        $this->container['projectModel']->disable($project);
        self::assertSame([], $this->model->projects());
        self::assertFalse($this->model->change($this->add(),1,'review',[],$project));
    }

    public function testCustomRoleWithARestrictedFirstColumnIsNotEligible(): void
    {
        $id = $this->add();
        $project = $this->container['projectModel']->create(['name'=>'Team']);
        $column = (int)$this->container['columnModel']->getFirstColumnId($project);
        $role = $this->container['projectRoleModel']->create($project, 'Restricted');
        $this->container['columnRestrictionModel']->create($project, $role, $column,
            ColumnRestrictionModel::RULE_BLOCK_TASK_CREATION);
        $roles = $this->container['projectUserRoleModel'];
        $roles->addUser($project, $this->owner, 'Restricted');
        $this->container['memoryCache']->flush();
        self::assertFalse($this->container['helper']->projectRole->canCreateTaskInColumn($project, $column));
        self::assertSame([], $this->model->projects());
        self::assertFalse($this->model->change($id,1,'review',[],$project));
        self::assertSame(0, $this->container['db']->table('tasks')->count());
        $roles->changeUserRole($project, $this->owner, Role::PROJECT_MEMBER);
        $this->container['memoryCache']->flush();
        self::assertSame([$project=>'Team'], $this->model->projects());
    }

    public function testOwnerAndRpcScope(): void
    {
        $id = $this->add();
        $api = new Procedure($this->container);
        $row = $api->getMyRenewals()['renewals'][0];
        self::assertSame(['id','name','amount_minor','currency','cycle','renewal','notice','deadline',
            'review_day','cancelled','review_requested','task_id'], array_keys($row));
        self::assertSame(1009, $row['amount_minor']);
        $this->login('another',Role::APP_ADMIN);
        self::assertSame([], $api->getMyRenewals()['renewals']);
        self::assertSame([], $api->getMyRenewals()['totals']);
        foreach (['keep','cancel','restore','edit','delete','review','revert'] as $intent) {
            self::assertFalse($this->model->change($id,1,$intent,self::COST));
            self::assertFalse($this->model->settled($id,1,$intent === 'delete' ? 'keep' : $intent));
        }
        $this->container['api']->global = true;
        $this->expectException(AccessDeniedException::class);
        $api->getMyRenewals();
    }

    public function testRemovalCascadesAndInactiveSessionCannotRead(): void
    {
        $id = $this->add();
        self::assertTrue($this->model->change($id,1,'review',[],$this->project()));
        $this->container['userModel']->remove($this->owner);
        foreach (['tally_costs','tally_reviews'] as $table) {
            self::assertSame(0, $this->container['db']->table($table)->count());
        }
        self::assertSame(0, $this->add());
        $this->expectException(AccessDeniedException::class);
        (new Procedure($this->container))->getMyRenewals();
    }

    public function testNativeListenersRunAfterTheReservationIsCommitted(): void
    {
        $project = $this->project();
        $id = $this->add();
        $seen = null;
        $this->container['hook']->on('model:task:creation:aftersave', function () use (&$seen, $id) {
            $db = $this->container['db'];
            $seen = [$db->getConnection()->inTransaction(),
                (int)$db->table('tally_costs')->eq('id', $id)->findOneColumn('revision'),
                $db->table('tally_reviews')->findOne()];
        });
        self::assertTrue($this->model->change($id,1,'review',[],$project));
        [$open, $revision, $reservation] = $seen;
        self::assertFalse($open);
        self::assertSame(2, $revision);
        self::assertNull($reservation['task_id']);
        self::assertMatchesRegularExpression('/^tally-[a-f0-9]{32}$/', $reservation['reference']);
        $task = $this->container['db']->table('tasks')->findOne();
        self::assertSame($reservation['reference'], $task['reference']);
        self::assertSame((int)$task['id'], (int)$this->container['db']->table('tally_reviews')->findOneColumn('task_id'));
    }

    public function testReviewFollowsATaskMovedOnCreation(): void
    {
        [$home, $inbox] = [$this->project('Home'), $this->project('Inbox')];
        $id = $this->add();
        $this->container['hook']->on('model:task:creation:aftersave', function ($task) use ($inbox) {
            $this->container['taskProjectMoveModel']->moveToProject($task, $inbox);
        });
        self::assertTrue($this->model->change($id,1,'review',[],$home));
        $task = $this->container['db']->table('tasks')->findOne();
        self::assertSame($inbox, (int)$task['project_id']);
        self::assertSame((int)$task['id'], $this->row()['task_id']);
        $this->container['projectUserRoleModel']->removeUser($inbox, $this->owner);
        self::assertNull($this->row()['task_id']);
        self::assertTrue($this->row()['review_requested']);
    }

    public function testRewrittenReferenceNeverAllowsASecondTask(): void
    {
        $project = $this->project();
        $id = $this->add();
        $this->container['hook']->on('model:task:creation:prepare', function (array &$values) {
            $values['reference'] = 'rewritten-'.bin2hex(random_bytes(4));
        });
        self::assertTrue($this->model->change($id,1,'review',[],$project));
        $task = $this->container['db']->table('tasks')->findOne();
        self::assertStringStartsWith('rewritten-', $task['reference']);
        self::assertSame((int)$task['id'], $this->row()['task_id']);
        self::assertFalse($this->model->change($id,2,'review',[],$project));
        self::assertSame(1, $this->container['db']->table('tasks')->count());
    }

    public function testRewrittenReferenceThenThrowKeepsTheCycleReserved(): void
    {
        $project = $this->project();
        $id = $this->add();
        $this->container['hook']->on('model:task:creation:prepare', function (array &$values) {
            $values['reference'] = 'rewritten-'.bin2hex(random_bytes(4));
        });
        $this->container['hook']->on('model:task:creation:aftersave', function () {
            throw new \RuntimeException('Interrupted after save');
        });
        self::assertFalse($this->model->change($id,1,'review',[],$project));
        self::assertSame(1, $this->container['db']->table('tally_reviews')->count());
        self::assertFalse($this->model->change($id,2,'review',[],$project));
        self::assertSame(1, $this->container['db']->table('tasks')->count());
    }

    public function testListenerCommitsBeforeThrowing(): void
    {
        $project = $this->project();
        $id = $this->add();
        $this->container['hook']->on('model:task:creation:aftersave', function () {
            $this->container['db']->closeTransaction();
            throw new \RuntimeException('Interrupted after commit');
        });
        self::assertTrue($this->model->change($id,1,'review',[],$project));
        self::assertGreaterThan(0, $this->row()['task_id']);
        self::assertFalse($this->model->change($id,2,'review',[],$project));
        self::assertSame(1, $this->container['db']->table('tasks')->count());
    }

    public function testListenerRollbackFreesTheCycleForARetry(): void
    {
        $project = $this->project();
        $id = $this->add();
        $once = true;
        $this->container['hook']->on('model:task:creation:prepare', function () use (&$once) {
            if ($once) {
                $this->container['db']->startTransaction();
            }
        });
        $this->container['hook']->on('model:task:creation:aftersave', function () use (&$once) {
            if ($once) {
                $once = false;
                $this->container['db']->cancelTransaction();
            }
        });
        self::assertFalse($this->model->change($id,1,'review',[],$project));
        self::assertSame(0, $this->container['db']->table('tasks')->count());
        self::assertFalse($this->row()['review_requested']);
        self::assertSame(2, $this->row()['revision']);
        self::assertFalse($this->model->settled($id,1,'review'));
        self::assertTrue($this->model->change($id,2,'review',[],$project));
        self::assertGreaterThan(0, $this->row()['task_id']);
    }

    public function testFailedCreationFreesTheCycle(): void
    {
        $project = $this->project();
        $id = $this->add();
        $once = true;
        $this->container['hook']->on('model:task:creation:prepare', function () use (&$once) {
            if ($once) {
                $once = false;
                throw new \RuntimeException('Refused before saving');
            }
        });
        self::assertFalse($this->model->change($id,1,'review',[],$project));
        self::assertSame(0, $this->container['db']->table('tally_reviews')->count());
        self::assertTrue($this->model->change($id,2,'review',[],$project));
        self::assertSame(1, $this->container['db']->table('tasks')->count());
    }

    public function testInterruptedLinkIsRecoveredByReference(): void
    {
        $project = $this->project();
        [$linked, $lost] = [$this->add(), $this->add(['name'=>'Lost'])];
        $db = $this->container['db'];
        // A request committed both reservations, then died: one after creating its task, one before.
        foreach ([$linked=>'a', $lost=>'b'] as $id=>$fill) {
            self::assertTrue($db->table('tally_reviews')->insert(['cost_id'=>$id, 'renewal'=>'2032-01-31',
                'reference'=>'tally-'.str_repeat($fill, 32)]));
        }
        $task = $this->container['taskCreationModel']->create(['title'=>'Review a renewal in Tally',
            'project_id'=>$project, 'reference'=>'tally-'.str_repeat('a', 32)]);
        self::assertSame($task, $this->rowById($linked)['task_id']);
        self::assertNull($this->rowById($lost)['task_id']);
        self::assertTrue($this->rowById($lost)['review_requested']);
        foreach ([$linked, $lost] as $id) {
            self::assertFalse($this->model->change($id,1,'review',[],$project));
        }
        self::assertSame(1, $db->table('tasks')->count());
        $this->container['projectUserRoleModel']->removeUser($project, $this->owner);
        self::assertNull($this->rowById($linked)['task_id']);
    }

    public function testAccountLimitDoesNotHideTotalsOrBlockOtherUsers(): void
    {
        $db = $this->container['db'];
        $db->startTransaction();
        for ($i=1; $i<Renewals::LIMIT; $i++) {
            $db->table('tally_costs')->insert(['user_id'=>$this->owner, 'request_key'=>sprintf('%032x',$i)]
                + Billing::parse(self::COST));
        }
        $db->closeTransaction();
        self::assertGreaterThan(0, $this->add());
        self::assertSame(0, $this->add());
        self::assertSame(1009 * Renewals::LIMIT, $this->model->overview()['totals']['USD']['monthly']);
        $this->login('next');
        self::assertGreaterThan(0, $this->add());
    }

    public function testControllerRequiresPostAndFormToken(): void
    {
        $id = $this->add();
        $controller = new TallyController($this->container);
        foreach (['GET','POST'] as $method) {
            $this->container['request'] = new Request($this->container, ['REQUEST_METHOD'=>$method], [], [
                'id'=>(string)$id, 'intent'=>'cancel', 'revision'=>'1',
                'csrf_token'=>$method === 'GET' ? $this->container['token']->getCSRFToken() : '',
            ]);
            try {
                $controller->update();
                self::fail('Expected a forbidden response');
            } catch (AccessForbiddenException) {
                self::assertFalse($this->row()['cancelled']);
            }
        }
    }

    public function testNewCycleResetsBillingDayAfterWeeklyAdvance(): void
    {
        $id = $this->add(['cycle'=>'weekly']);
        self::assertTrue($this->model->change($id,1,'keep'));
        self::assertSame('2032-02-07',$this->row()['renewal']);
        self::assertTrue($this->model->change($id,2,'edit',['renewal'=>'2032-02-07'] + self::COST));
        self::assertTrue($this->model->change($id,3,'keep'));
        self::assertSame('2032-03-07',$this->row()['renewal']);
    }
}
