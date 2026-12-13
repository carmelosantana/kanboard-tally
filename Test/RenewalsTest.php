<?php
namespace Kanboard\Plugin\Tally\Test;

use DateTimeImmutable;
use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Server;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Plugin\Tally\Controller\TallyController;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Tally\Api\Procedure;
use Kanboard\Plugin\Tally\Model\Billing;
use Kanboard\Plugin\Tally\Model\Renewals;
use Kanboard\Plugin\Tally\Plugin;
use KanboardTests\units\Base;

final class RenewalsTest extends Base
{
    private Renewals $model;
    private int $owner;
    private const COST = ['name'=>' Paper club ', 'currency'=>'USD', 'amount'=>'10.09',
        'cycle'=>'monthly', 'renewal'=>'2032-01-31', 'notice'=>'7'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['api'] = new class extends Server {
            public bool $global = false;
            public function getUsername(): string { return $this->global ? 'jsonrpc' : 'reader'; }
        };
        (new Plugin($this->container))->initialize();
        (new SchemaHandler($this->container))->loadSchema('Tally');
        $this->model = $this->container['tallyRenewals'];
        $this->owner = $this->login('reader');
    }

    private function login(string $name, string $role = Role::APP_USER): int
    {
        $users = $this->container['userModel'];
        $id = $users->create(['username'=>$name, 'timezone'=>'America/New_York', 'role'=>$role]);
        $this->container['userSession']->initialize($users->getById($id));
        return $id;
    }

    private function add(array $overrides = []): int
    {
        return $this->model->add($overrides + self::COST, bin2hex(random_bytes(16)));
    }

    private function row(): array
    {
        return $this->model->overview()['renewals'][0];
    }

    public function testMetadataAndInput(): void
    {
        $json = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true);
        self::assertSame($json['version'], (new Plugin($this->container))->getPluginVersion());
        self::assertSame(['Harbor','Switchboard'], array_column($json['recommends'],'plugin'));
        foreach (['-5', '1e4', '0.001', '3.', '1234567890', '1,000', [], ''] as $input) {
            self::assertSame(0, $this->add(['amount'=>$input]));
        }
        foreach (['name'=>' ', 'notice'=>'366', 'renewal'=>'2032-02-30', 'currency'=>'ZZZ', 'cycle'=>'daily'] as $k=>$v) {
            self::assertSame(0, $this->add([$k=>$v]));
        }
        self::assertSame(0, $this->add(['currency'=>'JPY','amount'=>'1.0']));
        self::assertSame(0, $this->model->add(self::COST, 'bad'));
        self::assertSame('123456789.005', Billing::format(123456789005, 'KWD'));
        self::assertSame('40', Billing::format(40, 'JPY'));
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

    private function project(): int
    {
        return $this->container['projectModel']->create(['name'=>'Personal'], $this->owner, true);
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
        foreach (['keep','cancel','restore','edit','delete','review'] as $intent) {
            self::assertFalse($this->model->change($id,1,$intent,self::COST));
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

    public function testRollbackLeavesNoBrokenReservation(): void
    {
        $project = $this->project();
        $id = $this->add();
        $this->container['hook']->on('model:task:creation:aftersave', function () {
            $this->container['db']->cancelTransaction();
        });
        self::assertFalse($this->model->change($id,1,'review',[],$project));
        self::assertFalse($this->row()['review_requested']);
        self::assertSame(1, $this->row()['revision']);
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
