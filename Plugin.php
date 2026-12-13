<?php
namespace Kanboard\Plugin\Tally;

use Kanboard\Core\Plugin\Base;
use Kanboard\Plugin\Tally\Api\Procedure;
use Kanboard\Plugin\Tally\Model\Renewals;

final class Plugin extends Base
{
    public function initialize()
    {
        $this->container['tallyRenewals'] = static fn ($c) => new Renewals($c);
        if (isset($this->container['api'])) {
            $this->api->getProcedureHandler()->withObject(new Procedure($this->container));
        }
    }

    public function getPluginName() { return 'Tally'; }
    public function getPluginAuthor() { return 'Carmelo Santana'; }
    public function getPluginVersion() { return json_decode(file_get_contents(__DIR__.'/plugin.json'), true)['version']; }
    public function getCompatibleVersion() { return '>=1.2.47'; }
    public function getPluginDescription() { return t('Review private recurring costs and decide before the next charge.'); }
    public function getPluginHomepage() { return 'https://github.com/carmelosantana/kanboard-tally'; }
    public function getPluginLicense() { return 'MIT'; }
}
