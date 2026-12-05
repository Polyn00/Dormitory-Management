<?php
require_once __DIR__ . '/icons.php';

function render_password_field(
    string $id,
    string $name,
    string $label,
    string $placeholder,
    string $autocomplete,
    string $matchId = '',
    string $error = ''
): void {
    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    $newPassword = $autocomplete === 'new-password';
    $showHint = $newPassword && $matchId === '';
    ?>
    <div class="room-field password-field" data-password-field>
        <label for="<?= $escape($id) ?>"><?= $escape($label) ?></label>
        <div class="password-field-control">
            <input type="password" id="<?= $escape($id) ?>" name="<?= $escape($name) ?>"
                placeholder="<?= $escape($placeholder) ?>" autocomplete="<?= $escape($autocomplete) ?>"
                <?= $newPassword ? 'minlength="12" maxlength="72"' : '' ?>
                <?= $matchId !== '' ? 'data-password-match="' . $escape($matchId) . '"' : '' ?>
                <?= $error !== '' ? 'aria-invalid="true"' : '' ?>
                aria-describedby="<?= $escape(($showHint ? $id . '-hint ' : '') . $id . '-error') ?>" required>
            <button class="password-visibility" type="button" data-password-visibility
                aria-controls="<?= $escape($id) ?>" aria-label="<?= $escape('Show ' . strtolower($label)) ?>" aria-pressed="false" hidden>
                <span class="password-eye"><?= icon('view', 17) ?></span>
                <span class="password-eye-off"><?= icon('eye-off', 17) ?></span>
            </button>
        </div>
        <?php if ($showHint): ?><small class="password-field-hint" id="<?= $escape($id) ?>-hint">At least 12 characters. Maximum 72 bytes.</small><?php endif; ?>
        <small class="password-field-error" id="<?= $escape($id) ?>-error" role="status"><?= $escape($error) ?></small>
    </div>
    <?php
}
