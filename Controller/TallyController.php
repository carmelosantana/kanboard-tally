<?php
namespace Kanboard\Plugin\Tally\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Tally\Model\Billing;

final class TallyController extends BaseController
{
    public function index(): void
    {
        $this->showList();
    }

    private function showList(array $invalid = [], int $editing = 0): void
    {
        $model = $this->tallyRenewals;
        if (!$model->owner()) {
            throw new AccessForbiddenException();
        }
        $data = $model->overview();
        $this->response->html($this->helper->layout->app('Tally:tally/index', [
            'title'=>t('Tally'), 'today'=>$data['today'], 'totals'=>$data['totals'],
            'active'=>array_filter($data['renewals'], fn ($row) => !$row['cancelled']),
            'cancelled'=>array_filter($data['renewals'], fn ($row) => $row['cancelled']),
            'projects'=>$model->projects(), 'invalid'=>$invalid, 'editing'=>$editing,
        ]));
    }

    public function update(): void
    {
        if (!$this->request->isPost() || !$this->tallyRenewals->owner()) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
        $field = function (string $name): string {
            $value = $this->request->getRawValue($name);
            return is_string($value) ? $value : '';
        };
        $integer = fn ($name) => (int)filter_var($field($name), FILTER_VALIDATE_INT);
        $intent = $field('intent');
        $id = $integer('id');
        $revision = $integer('revision');
        $data = [];
        if ($intent === 'create' || $intent === 'edit') {
            foreach (['name','currency','cycle','amount','notice','renewal'] as $key) {
                $data[$key] = $field($key);
            }
            if (!Billing::parse($data)) {
                // Retain the submitted revision so a correction cannot overwrite a newer edit.
                $data['revision'] = $revision;
                $data['request_key'] = $field('request_key');
                $this->showList($data, $intent === 'create' ? 0 : $id);
                return;
            }
        }
        if ($intent === 'create') {
            $id = $this->tallyRenewals->add($data, $field('request_key'));
            $ok = $id > 0;
        } else {
            $ok = $this->tallyRenewals->change($id, $revision, $intent, $data, $integer('destination'));
        }
        if (!$ok) {
            $this->flash->failure(match ($intent) {
                'create'=>t('Unable to add this cost. Check the 500 cost limit and try again.'),
                'review'=>t('Check the project, review date and existing tasks before trying again.'),
                default=>t('This cost changed or is unavailable. Check the refreshed list.'),
            });
        }
        $anchor = $ok && $intent !== 'delete' ? 'tally-'.$id : '';
        $this->response->redirect($this->helper->url->to('TallyController', 'index', ['plugin'=>'Tally'], $anchor));
    }
}
