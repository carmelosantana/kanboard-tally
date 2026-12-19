<?php
namespace Kanboard\Plugin\Tally;

use Kanboard\Core\Plugin\Base;
use Kanboard\Plugin\Tally\Api\Procedure;
use Kanboard\Plugin\Tally\Model\McpTools;
use Kanboard\Plugin\Tally\Model\Renewals;

final class Plugin extends Base
{
    public function initialize()
    {
        $this->container['tallyRenewals'] = static fn ($c) => new Renewals($c);
        if (isset($this->container['api'])) {
            $this->api->getProcedureHandler()->withObject(new Procedure($this->container));
        }
        if (!isset($this->container['hook'])) {
            return;
        }
        $this->hook->on('kit:apps', fn () => [[
            'id'=>'tally.renewals', 'label'=>t('Tally'), 'icon'=>'repeat',
            'keywords'=>['renewals', 'subscriptions', 'bills', 'expenses'],
            'route'=>['TallyController', 'index', 'plugin'=>'Tally'],
            'can'=>fn (array $user): bool => $this->helper->user->hasAccess('TallyController','index'),
        ]]);
        $this->hook->on('template:header:dropdown', ['template'=>'Tally:tally/link']);
    }

    public function onStartup()
    {
        if (strcasecmp((string)$this->router->getPlugin(), 'Tally') === 0) {
            $this->hook->on('template:layout:css', ['template'=>'plugins/Tally/Assets/css/tally.css']);
            $this->hook->on('template:layout:js', ['template'=>'plugins/Tally/Assets/js/tally.js']);
        }
    }

    /** Local handlers behind mcp-tools.json, called by McpServer when it is installed. */
    public function getMcpHandlers(): array
    {
        return (new McpTools($this->container))->handlers();
    }

    public function getPluginName() { return 'Tally'; }
    public function getPluginAuthor() { return 'Carmelo Santana'; }
    public function getPluginVersion() { return json_decode(file_get_contents(__DIR__.'/plugin.json'), true)['version']; }
    public function getCompatibleVersion() { return '>=1.2.47'; }
    public function getPluginDescription() { return t('Review private recurring costs and decide before the next charge.'); }
    public function getPluginHomepage() { return 'https://github.com/carmelosantana/kanboard-tally'; }
    public function getPluginLicense() { return 'MIT'; }
}
