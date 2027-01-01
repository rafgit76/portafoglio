<?php

/** @return list<string> */
function history_year_options(array $dates): array
{
    $years = [];
    foreach ($dates as $date) {
        if (is_string($date) && preg_match('/^([1-9][0-9]{3})(?:-|$)/D', $date, $match)) {
            $years[$match[1]] = $match[1];
        }
    }
    rsort($years, SORT_STRING);
    return $years;
}

function history_selected_year(mixed $requested, array $years, ?string $default = null): string
{
    if ($requested === 'all' || in_array($requested, $years, true)) {
        return $requested;
    }
    return $default ?? $years[0] ?? 'all';
}

function history_rows_for_year(array $rows, string $field, string $year): array
{
    if ($year === 'all') {
        return $rows;
    }
    return array_values(array_filter($rows, static fn(array $row): bool =>
        str_starts_with((string) ($row[$field] ?? ''), $year . '-')
    ));
}

function history_year_select(array $years, string $year, string $name = 'year', string $label = 'Anno'): void
{
    ?>
    <label class="history-year-select">
        <span><?= e($label) ?></span>
        <select name="<?= e($name) ?>">
            <option value="all"<?= $year === 'all' ? ' selected' : '' ?>>Tutti gli anni</option>
            <?php foreach ($years as $option): ?>
                <option value="<?= e($option) ?>"<?= $year === $option ? ' selected' : '' ?>><?= e($option) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <?php
}
