<?php

/*
 * Launch closure 2026-12-17 (hands-on journey 2): on Upcoming joiners the Name column showed "Sneha Joshi" one letter a
 * line at 1440 px. `overflow-wrap: anywhere` on the person chip's name lets a table's auto layout shrink the column to a
 * single character; `break-word` breaks only a word too long for its line and sizes the column to whole words.
 */

it('never lets a person\'s name in a table shrink to one letter a line', function () {
    $css = file_get_contents(resource_path('css/filament/admin/theme.css'));
    preg_match_all('/\.pos-person-inline-name\s*\{([^}]*)\}/', $css, $rules);

    expect($rules[1])->not->toBeEmpty();
    foreach ($rules[1] as $body) {
        expect($body)->not->toContain('anywhere');
    }
});
