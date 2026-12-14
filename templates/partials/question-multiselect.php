<?php /* Any number of options (check boxes). Variables: see question.php. */ ?>
<?php foreach ($q['options'] as $qfOption): $qfOptionId = $qfId . '-' . (int) $qfOption['id']; ?>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="<?= $qfOptionId ?>" name="q[<?= (int) $q['id'] ?>][]" value="<?= e($qfOption['key']) ?>"<?= in_array($qfOption['key'], (array) $qfValue, true) ? ' checked' : '' ?>>
                            <label class="form-check-label" for="<?= $qfOptionId ?>"><?= e($qfOption['label']) ?></label>
                        </div>
<?php endforeach; ?>
