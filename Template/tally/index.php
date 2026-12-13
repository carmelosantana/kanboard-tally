<?php
use Kanboard\Plugin\Tally\Model\Billing;

$update = $this->url->href('TallyController', 'update', ['plugin'=>'Tally']);
$cycles = ['weekly'=>t('Weekly'), 'monthly'=>t('Monthly'), 'quarterly'=>t('Quarterly'), 'yearly'=>t('Yearly')];
$escape = fn ($value) => $this->text->e((string)$value);
// Kanboard's date helper applies the instance date format to these calendar dates.
$pretty = fn ($day) => $this->dt->date($day);
$soon = (new DateTimeImmutable($today))->modify('+7 days')->format('Y-m-d');
$earliest = null;
foreach ($active as $item) {
    if ($item['deadline'] >= $today && (!$earliest || $item['deadline'] < $earliest['deadline'])) {
        $earliest = $item;
    }
}
$identify = function (array $row) { ?>
    <?= $this->form->csrf() ?>
    <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
    <input type="hidden" name="revision" value="<?= (int)$row['revision'] ?>">
<?php };
$editor = function (array $row = []) use ($update, $escape, $cycles, $identify, $invalid, $editing, $stale) {
    $bad = $invalid && $editing === ($row['id'] ?? 0);
    $values = $bad ? $invalid + $row : $row;
    $currency = $values['currency'] ?? 'USD';
    $amount = $values['amount'] ?? ($row ? Billing::format($row['amount_minor'], $currency) : '');
    ?>
    <form class="tl-editor" method="post" action="<?= $update ?>">
        <?php if ($row): ?>
            <?php $identify($values) ?>
        <?php else: ?>
            <?= $this->form->csrf() ?>
            <input type="hidden" name="request_key" value="<?= $escape($values['request_key'] ?? bin2hex(random_bytes(16))) ?>">
        <?php endif ?>
        <?php if ($bad && $stale): ?>
            <p class="tl-wide" role="alert"><?= t('This cost changed while you were editing. Your changes are below. Save again to apply them.') ?></p>
        <?php elseif ($bad && str_contains((string)($values['amount'] ?? ''), ',')): ?>
            <p class="tl-wide" role="alert"><?= t('Use a decimal point, not a comma, for example 9.99. Leave out thousands separators.') ?></p>
        <?php elseif ($bad): ?>
            <p class="tl-wide" role="alert"><?= t('Check the name, date and price. Use a decimal point and the currency’s precision, for example USD 9.99, JPY 900 or KWD 1.250.') ?></p>
        <?php endif ?>
        <label class="tl-wide"><?= t('Cost name') ?>
            <input required name="name" type="text" maxlength="80" placeholder="<?= t('Music subscription') ?>" value="<?= $escape($values['name'] ?? '') ?>">
        </label>
        <label><?= t('Amount') ?>
            <input required name="amount" type="text" maxlength="13" inputmode="decimal" placeholder="9.99" value="<?= $escape($amount) ?>">
        </label>
        <label><?= t('Currency') ?>
            <select name="currency">
            <?php foreach (Billing::CURRENCIES as $code=>$digits): ?>
                <option <?= $currency === $code ? 'selected' : '' ?>><?= $code ?></option>
            <?php endforeach ?>
            </select>
        </label>
        <label><?= t('Billing cycle') ?>
            <select name="cycle">
            <?php foreach ($cycles as $key=>$label): ?>
                <option value="<?= $key ?>" <?= ($values['cycle'] ?? 'monthly') === $key ? 'selected' : '' ?>><?= $label ?></option>
            <?php endforeach ?>
            </select>
        </label>
        <label><?= t('Notice days') ?>
            <input required name="notice" type="number" min="0" max="365" value="<?= $escape($values['notice'] ?? '0') ?>">
        </label>
        <label class="tl-date"><?= t('Next renewal') ?>
            <input required name="renewal" type="date" min="1000-01-01" max="9999-12-31" value="<?= $escape($values['renewal'] ?? '') ?>">
        </label>
        <button class="tl-primary" name="intent" value="<?= $row ? 'edit' : 'create' ?>"><?= $row ? t('Save changes') : t('Add cost') ?></button>
    </form>
<?php }; ?>
<main class="tally">
    <div class="tl-between">
        <h1><?= t('Tally') ?></h1>
        <span class="tl-muted"><i class="fa fa-lock" aria-hidden="true"></i> <?= t('Only you') ?></span>
    </div>
    <?php if (!$active): ?>
        <p><?= t('Track the next charge and the last day to cancel. For a trial, enter the price you’ll pay when it ends.') ?></p>
    <?php endif ?>
    <details class="tl-add" <?= !$active || ($invalid && !$editing) ? 'open' : '' ?>>
        <summary><?= t('Add a recurring cost') ?></summary>
        <?php $editor() ?>
    </details>
    <?php if ($active): ?>
        <table class="tl-totals" aria-label="<?= t('Estimated recurring costs') ?>">
            <thead><tr><th><?= t('Currency') ?></th><th><?= t('Monthly') ?></th><th><?= t('Yearly') ?></th></tr></thead>
            <tbody>
            <?php foreach ($totals as $code=>$sum): ?>
                <tr><th scope="row"><?= $escape($code) ?></th>
                    <td><?= Billing::format($sum['monthly'], $code) ?></td>
                    <td><?= Billing::format($sum['yearly'], $code) ?></td></tr>
            <?php endforeach ?>
            </tbody>
        </table>
        <section class="tl-active">
            <div class="tl-between">
                <h2><?= t('Next renewals') ?></h2>
                <span class="tl-muted"><?= t('%d active', count($active)) ?></span>
            </div>
            <?php if ($earliest && $earliest['id'] !== reset($active)['id']): ?>
                <p class="tl-earliest">
                    <?= t('First cancellation deadline') ?> ·
                    <a href="#tally-<?= $earliest['id'] ?>"><?= $escape($earliest['name']) ?></a>
                    <time datetime="<?= $escape($earliest['deadline']) ?>"><?= $pretty($earliest['deadline']) ?></time>
                </p>
            <?php endif ?>
            <?php foreach ($active as $row):
                $id = $row['id'];
                $renewal = $row['renewal'];
                $deadline = $row['deadline']; ?>
                <article id="tally-<?= $id ?>" aria-labelledby="tl-name-<?= $id ?>">
                    <div class="tl-main">
                        <div>
                            <h3 id="tl-name-<?= $id ?>"><?= $escape($row['name']) ?></h3>
                            <span><?= $escape($row['currency']) ?> <?= Billing::format($row['amount_minor'], $row['currency']) ?></span>
                            <span class="tl-muted"> · <?= $cycles[$row['cycle']] ?></span>
                        </div>
                        <div class="tl-dates">
                            <div><?= $renewal < $today ? t('Was due') : t('Renews') ?>
                                <time class="tl-renewal" datetime="<?= $escape($renewal) ?>"><?= $pretty($renewal) ?></time>
                            </div>
                            <div class="<?= $deadline <= $soon ? 'tl-soon' : 'tl-muted' ?>">
                                <?= $deadline < $today ? t('Deadline passed') : ($deadline === $today ? t('Cancel today') : t('Cancel by')) ?>
                                <time class="tl-deadline" datetime="<?= $escape($deadline) ?>"><?= $pretty($deadline) ?></time>
                            </div>
                        </div>
                        <form class="tl-actions" method="post" action="<?= $update ?>">
                            <?php $identify($row) ?>
                            <button name="intent" value="keep" class="tl-primary"><?= t('Keep') ?></button>
                            <button name="intent" value="cancel"><?= t('Cancel') ?></button>
                        </form>
                    </div>
                    <?php if ($undo === $id && $row['previous_renewal']): ?>
                        <form class="tl-undo" method="post" action="<?= $update ?>">
                            <?php $identify($row) ?>
                            <p role="status"><?= t('Kept. Previous renewal') ?>
                                <time datetime="<?= $escape($row['previous_renewal']) ?>"><?= $pretty($row['previous_renewal']) ?></time></p>
                            <button name="intent" value="revert"><?= t('Undo') ?></button>
                        </form>
                    <?php endif ?>
                    <div class="tl-links">
                        <?php if ($row['task_id']): ?>
                            <a class="tl-task" href="<?= $this->url->href('TaskViewController','show',['task_id'=>$row['task_id']]) ?>"><?= t('Review task #%d', $row['task_id']) ?></a>
                        <?php elseif ($row['review_requested']): ?>
                            <span><?= t('Review requested · task unavailable') ?></span>
                        <?php elseif ($row['review_day'] >= $today): ?>
                            <details class="tl-review">
                                <summary><?= t('Decide before it renews') ?></summary>
                                <?php if ($projects): ?>
                                    <p><?= t('The project will see “Review a renewal in Tally”, assigned to you and due %s. The name and price stay private.', $pretty($row['review_day'])) ?></p>
                                    <form method="post" action="<?= $update ?>" class="tl-actions">
                                        <?php $identify($row) ?>
                                        <label><?= t('Project') ?>
                                            <select required name="destination">
                                                <option value=""><?= t('Choose a project') ?></option>
                                                <?php foreach ($projects as $pid=>$name): ?>
                                                    <option value="<?= (int)$pid ?>"><?= $escape($name) ?></option>
                                                <?php endforeach ?>
                                            </select>
                                        </label>
                                        <button class="tl-primary" name="intent" value="review"><?= t('Create task') ?></button>
                                    </form>
                                <?php else: ?>
                                    <p><?= t('Join or create a project where you can add tasks.') ?></p>
                                <?php endif ?>
                            </details>
                        <?php else: ?>
                            <span><?= t('Review date passed') ?></span>
                        <?php endif ?>
                        <details class="tl-edit" <?= $invalid && $editing === $id ? 'open' : '' ?>>
                            <summary><?= t('Edit') ?></summary>
                            <?php $editor($row) ?>
                        </details>
                    </div>
                </article>
            <?php endforeach ?>
            <p class="tl-muted"><?= t('Keep advances the renewal, and Undo right after puts it back. Cancel stops tracking here. Cancel with the provider separately.') ?></p>
        </section>
    <?php endif ?>
    <?php if ($cancelled): ?>
        <section class="tl-cancelled">
            <h2><?= t('Cancelled') ?></h2>
            <p><?= t('Tracking stopped. Contact the provider to stop charges. Existing tasks stay in Kanboard.') ?></p>
            <?php foreach ($cancelled as $row): ?>
                <article id="tally-<?= $row['id'] ?>">
                    <div class="tl-between">
                        <div>
                            <h3><?= $escape($row['name']) ?></h3>
                            <?= $escape($row['currency']) ?> <?= Billing::format($row['amount_minor'], $row['currency']) ?>
                            · <?= $cycles[$row['cycle']] ?>
                        </div>
                        <form method="post" action="<?= $update ?>">
                            <?php $identify($row) ?>
                            <button name="intent" value="restore"><?= t('Restore') ?></button>
                        </form>
                    </div>
                    <details>
                        <summary><?= t('Delete cost') ?></summary>
                        <form method="post" action="<?= $update ?>">
                            <?php $identify($row) ?>
                            <button name="intent" value="delete"><?= t('Permanently delete') ?></button>
                        </form>
                    </details>
                </article>
            <?php endforeach ?>
        </section>
    <?php endif ?>
</main>
