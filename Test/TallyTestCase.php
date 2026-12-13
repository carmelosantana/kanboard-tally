<?php
namespace Kanboard\Plugin\Tally\Test;

use JsonRPC\Server;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Tally\Model\Renewals;
use Kanboard\Plugin\Tally\Plugin;
use KanboardTests\units\Base;

abstract class TallyTestCase extends Base
{
    protected Renewals $model;
    protected int $owner;
    protected const COST = ['name'=>' Paper club ', 'currency'=>'USD', 'amount'=>'10.09',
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

    protected function login(string $name, string $role = Role::APP_USER, string $zone = 'America/New_York'): int
    {
        $users = $this->container['userModel'];
        $id = $users->create(['username'=>$name, 'password'=>'secret-'.$name, 'timezone'=>$zone, 'role'=>$role]);
        $this->container['userSession']->initialize($users->getById($id));
        return $id;
    }

    protected function add(array $overrides = []): int
    {
        return $this->model->add($overrides + self::COST, bin2hex(random_bytes(16)));
    }

    protected function row(int $index = 0): array
    {
        return $this->model->overview()['renewals'][$index];
    }

    protected function rowById(int $id): array
    {
        foreach ($this->model->overview()['renewals'] as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }
        self::fail('No Tally row '.$id);
    }

    protected function project(string $name = 'Personal'): int
    {
        return $this->container['projectModel']->create(['name'=>$name], $this->owner, true);
    }
}
