<?php
namespace Kanboard\Plugin\Tally\Api;

use JsonRPC\Exception\AccessDeniedException;
use Pimple\Container;

final class Procedure
{
    public function __construct(private Container $container) {}

    public function getMyRenewals(): array
    {
        $model = $this->container['tallyRenewals'];
        if ($this->container['api']->getUsername() === 'jsonrpc' || !$model->owner()) {
            throw new AccessDeniedException();
        }
        $data = $model->overview();
        foreach ($data['renewals'] as &$row) {
            unset($row['revision'], $row['previous_renewal']);
        }
        return $data;
    }
}
