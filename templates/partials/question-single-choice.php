<?php /* One option out of several (radio buttons). Variables: see question.php. */ ?>
<?php foreach ($q['options'] as $qfOption): $qfOptionId = $qfId . '-' . (int) $qfOption['id']; ?>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" id="<?= $qfOptionId ?>" name="q[<?= (int) $q['id'] ?>]" value="<?= e($qfOption['key']) ?>"<?= (string) $qfValue === $qfOption['key'] ? ' checked' : '' ?><?= $q['required'] && $qfOption === $q['options'][0] ? ' required' : '' ?>>
                            <label class="form-check-label" for="<?= $qfOptionId ?>"><?= e($qfOption['label']) ?></label>
                        </div>
<?php endforeach; ?>
