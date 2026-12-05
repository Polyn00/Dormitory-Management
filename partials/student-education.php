<?php
require_once __DIR__ . '/../models/student_education.php';

function render_student_education_fields(array $draft, bool $required = true): void
{
    $draft = StudentEducation::values($draft);
    $levels = StudentEducation::LEVELS;
    $level = $levels[$draft['education_level']] ?? null;
    $programLabel = $level['program'] ?? 'Course / Program';
    $yearLabel = $level['year'] ?? 'Year Level';
    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    $requiredAttribute = $required ? 'required' : '';
    ?>
    <div class="education-fields" data-education-fields
         data-education-required="<?= $required ? 'true' : 'false' ?>"
         data-education-options="<?= $escape(json_encode($levels, JSON_THROW_ON_ERROR)) ?>">
        <label class="room-field"><span>Education Level</span>
            <select name="education_level" <?= $requiredAttribute ?>>
                <option value="">Select education level</option>
                <?php foreach ($levels as $name => $options): ?>
                    <option value="<?= $escape($name) ?>" <?= $draft['education_level'] === $name ? 'selected' : '' ?>><?= $escape($name) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="room-field"><span>School / University</span>
            <input name="school_name" maxlength="200" value="<?= $escape($draft['school_name']) ?>" <?= $requiredAttribute ?>>
        </label>
        <label class="room-field"><span data-education-program><?= $escape($programLabel) ?></span>
            <input name="course_program" maxlength="200" value="<?= $escape($draft['course_program']) ?>" <?= $requiredAttribute ?>>
        </label>
        <label class="room-field"><span data-education-year><?= $escape($yearLabel) ?></span>
            <select name="year_level" <?= $requiredAttribute ?> <?= $level === null ? 'disabled' : '' ?>>
                <option value="">Select <?= $escape(strtolower($yearLabel)) ?></option>
                <?php foreach ($level['options'] ?? [] as $year): ?>
                    <option value="<?= $escape($year) ?>" <?= $draft['year_level'] === $year ? 'selected' : '' ?>><?= $escape($year) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
    </div>
    <?php
}

function render_student_education_summary(array $student): void
{
    ?>
    <dl class="education-summary">
        <?php foreach (StudentEducation::summary($student) as $label => $value): ?>
            <div>
                <dt><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></dt>
                <dd><?= htmlspecialchars($value === '' ? 'Not recorded' : $value, ENT_QUOTES, 'UTF-8') ?></dd>
            </div>
        <?php endforeach; ?>
    </dl>
    <?php if (StudentEducation::needsReview($student)): ?>
        <p class="room-muted">Academic information needs review.</p>
    <?php endif;
}
