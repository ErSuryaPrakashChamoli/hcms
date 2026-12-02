<?php

/*
 * Native dropdowns (2026-12-02): under Linux/Wayland the browser's own <select> popup can close as soon as the pointer
 * moves onto it, so no option could be picked (master upload name review, and every other dropdown). On mouse and
 * touchpad devices every single-choice <select> in the panel opens an in-page list instead (resources/js/select-list.js);
 * the <select> stays the field. Browser-checked: name review, table filters, a select inside a modal drawer.
 */

it('opens native single-choice dropdowns as an in-page list on mouse devices and keeps the select as the field', function () {
    $entry = file_get_contents(resource_path('js/humiq.js'));
    $js = file_get_contents(resource_path('js/select-list.js'));
    $css = file_get_contents(resource_path('css/filament/admin/theme.css'));

    expect($entry)->toContain("import './select-list.js';")
        // Mouse and touchpad only (phones keep their pickers), single choice only, with an opt-out.
        ->and($js)->toContain("matchMedia('(pointer: fine)')")->toContain('!el.multiple')->toContain('data-pos-native')
        // The browser's popup is never opened; a pick sets the option and fires what wire:model and x-model listen to.
        ->and($js)->toContain("document.addEventListener('mousedown'")->toContain('select.selectedIndex = item.option.index')
        ->toContain("new Event('input', { bubbles: true })")->toContain("new Event('change', { bubbles: true })")
        // Clicks in the list never reach the page, so a filters dropdown or a modal around the select stays open.
        ->and($js)->toContain('e.stopPropagation()')
        ->and($css)->toContain('.pos-sel-pop {')->toContain('--pos-z-select: 80;');
});
