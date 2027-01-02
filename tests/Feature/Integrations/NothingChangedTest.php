<?php

declare(strict_types=1);

require_once __DIR__.'/../../Support/stage36_outline.php';

it('looks, costs and prices as on main while everything is off (NF-173, NF-176)', function (): void {
    $directory = base_path('tests/Fixtures/stage36-baseline');
    $snapshot = stage36Snapshot($this);

    if (getenv('UPDATE_SNAPSHOTS') === '1') {
        @mkdir($directory, 0755, true);

        foreach ($snapshot as $name => $content) {
            file_put_contents($directory.'/'.$name.'.txt', $content);
        }
    }

    foreach ($snapshot as $name => $content) {
        $expected = (string) file_get_contents($directory.'/'.$name.'.txt');

        // The known differences: the two settings pages the functions are switched on at (WH-01 hides the sections
        // of the functions until they were switched on once, but not their settings), and the two stage 37 pages of
        // the admin hints, which are on after the update by the owner's decision D-429 («Что можно включить»,
        // «Подсказки»), and «Справка» of phase 2 (D-433). The texts stage 37 corrected (NF-189: «История цен»,
        // «Загрузка…»), the «Как это работает» blocks and own empty states of the lists (HN-12, with «Подробнее в
        // справке», HN-10) are written into the fixtures; the users list reads the `help` settings group once more
        // when the settings cache is cold, as the snapshot makes it (D-435).
        if ($name === 'admin-menu') {
            $added = array_values(array_diff(explode("\n", $content), explode("\n", $expected)));
            expect($added)->toBe(['a href=/admin/features', 'a href=/admin/manage-b2b-settings', 'a href=/admin/manage-integration-settings', 'a href=/admin/manage-help-settings', 'a href=/admin/help']);
            $content = implode("\n", array_values(array_diff(explode("\n", $content), $added)));
        }

        expect($content)->toBe($expected, $name);
    }
});
