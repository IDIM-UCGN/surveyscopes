<?php /* Free text. Variables: see question.php. */ ?>
                    <textarea class="form-control<?= $qfError !== null ? ' is-invalid' : '' ?>" id="<?= $qfId ?>" name="q[<?= (int) $q['id'] ?>]" rows="3" maxlength="<?= SS_ANSWER_MAX ?>"<?= $qfNative ? ' required' : '' ?><?= $qfError !== null ? ' aria-describedby="' . $qfId . '-error"' : '' ?>><?= e((string) $qfValue) ?></textarea>
