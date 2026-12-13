<?php
namespace Kanboard\Plugin\Tally\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Tally\Model\Billing;

final class TallyController extends BaseController
{
    public function index(): void
    {
        $this->showList([], 0, false, $this->request->getIntegerParam('undo'));
    }

    /**
     * @param array $input  Submitted form values to show again in the add form or the edited row
     * @param bool  $stale  The edit was refused because the cost changed after the form was opened
     */
    private function showList(array $input = [], int $editing = 0, bool $stale = false, int $undo = 0): void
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
            'projects'=>$model->projects(), 'invalid'=>$input, 'editing'=>$editing, 'stale'=>$stale, 'undo'=>$undo,
        ]));
    }

    public function update(): void
    {
        $model = $this->tallyRenewals;
        if (!$this->request->isPost() || !$model->owner()) {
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
                $this->showList($data + ['revision'=>$revision, 'request_key'=>$field('request_key')],
                    $intent === 'create' ? 0 : $id);
                return;
            }
        }
        if ($intent === 'create') {
            $id = $model->add($data, $field('request_key'));
            $ok = $id > 0;
        } else {
            $ok = $model->change($id, $revision, $intent, $data, $integer('destination'));
        }
        if (!$ok && $intent !== 'create' && $model->settled($id, $revision, $intent)) {
            // A second tap, or a resubmitted form, asked for what is already saved.
            $this->flash->success(t('Already saved. Nothing else changed.'));
            $ok = true;
        } elseif (!$ok && $intent === 'edit' && ($cost = $model->find($id)) && !$cost['cancelled']) {
            // Someone changed the cost after this form opened. Keep what was typed, against the current revision.
            $this->showList($data + ['revision'=>(int)$cost['revision']], $id, true);
            return;
        } elseif (!$ok) {
            $this->flash->failure(match ($intent) {
                'create'=>t('Unable to add this cost. Check the 500 cost limit and try again.'),
                'review'=>t('Check the project, review date and existing tasks before trying again.'),
                default=>t('This cost changed or is unavailable. Check the refreshed list.'),
            });
        }
        $params = ['plugin'=>'Tally'] + ($ok && $intent === 'keep' ? ['undo'=>$id] : []);
        $anchor = $ok && $intent !== 'delete' ? 'tally-'.$id : '';
        $this->response->redirect($this->helper->url->to('TallyController', 'index', $params, $anchor));
    }
}
