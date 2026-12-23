<?php /* One option out of several: radio buttons, or a dropdown when the question is set to show as one. Variables: see question.php. */ ?>
<?php if ($q['as_dropdown'] ?? false): ?>
                        <select class="form-select" id="<?= $qfId ?>" name="q[<?= (int) $q['id'] ?>]" aria-labelledby="<?= $qfId ?>-legend"<?= $qfNative ? ' required' : '' ?>>
                            <option value=""<?= (string) $qfValue === '' ? ' selected' : '' ?>><?= t('survey.dropdown_choose') ?></option>
<?php foreach ($q['options'] as $qfOption): ?>
                            <option value="<?= e($qfOption['key']) ?>"<?= (string) $qfValue === $qfOption['key'] ? ' selected' : '' ?>><?= e($qfOption['label']) ?></option>
<?php endforeach; ?>
                        </select>
<?php else: ?>
<?php foreach ($q['options'] as $qfOption): $qfOptionId = $qfId . '-' . (int) $qfOption['id']; ?>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" id="<?= $qfOptionId ?>" name="q[<?= (int) $q['id'] ?>]" value="<?= e($qfOption['key']) ?>"<?= (string) $qfValue === $qfOption['key'] ? ' checked' : '' ?><?= $qfNative && $qfOption === $q['options'][0] ? ' required' : '' ?>>
                            <label class="form-check-label" for="<?= $qfOptionId ?>"><?= e($qfOption['label']) ?></label>
                        </div>
<?php endforeach; ?>
<?php endif; ?>
