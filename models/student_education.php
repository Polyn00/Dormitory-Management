<?php

final class StudentEducation
{
    public const FIELDS = ['education_level', 'school_name', 'course_program', 'year_level'];
    public const LEVELS = [
        'Senior High School' => ['program' => 'Strand / Track', 'year' => 'Grade Level', 'options' => ['Grade 11', 'Grade 12']],
        'College' => ['program' => 'Course / Program', 'year' => 'Year Level', 'options' => ['1st Year', '2nd Year', '3rd Year', '4th Year', '5th Year']],
    ];

    public static function values(array $source): array
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            $values[$field] = is_string($source[$field] ?? null) ? trim($source[$field]) : '';
        }
        return $values;
    }

    public static function validate(array $input, ?array $existing = null): array
    {
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $input) && !is_string($input[$field])) {
                throw new DomainException('Enter valid academic information.');
            }
        }
        $values = self::values($input);
        if ($existing !== null && self::needsReview($existing) && $values === self::values([])) {
            return array_intersect_key($existing, $values);
        }
        $level = self::LEVELS[$values['education_level']] ?? null;
        if ($level === null) {
            throw new DomainException('Select Senior High School or College.');
        }
        foreach (['school_name' => 'School / University', 'course_program' => $level['program']] as $field => $label) {
            $value = $values[$field];
            if ($value === '' || !mb_check_encoding($value, 'UTF-8')
                || mb_strlen($value, 'UTF-8') > 200 || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                throw new DomainException('Enter a valid ' . $label . ' of up to 200 characters.');
            }
        }
        if (!in_array($values['year_level'], $level['options'], true)) {
            throw new DomainException('Select a valid ' . strtolower($level['year']) . ' for ' . $values['education_level'] . '.');
        }
        return $values;
    }

    public static function needsReview(array $student): bool
    {
        try {
            self::validate(self::values($student));
            return false;
        } catch (DomainException $exception) {
            return true;
        }
    }

    public static function summary(array $student): array
    {
        $values = self::values($student);
        $level = self::LEVELS[$values['education_level']] ?? null;
        return [
            'Education Level' => $values['education_level'],
            'School / University' => $values['school_name'],
            ($level['program'] ?? 'Course / Program or Strand / Track') => $values['course_program'],
            ($level['year'] ?? 'Year or Grade Level') => $values['year_level'],
        ];
    }
}
