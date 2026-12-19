<?php

use Tests\Support\OldBmsFixture;

function oldbmsfixture_lines(string $folder, string $name): array
{
    return file($folder.'/'.$name.'.csv', FILE_IGNORE_NEW_LINES);
}

it('writes the eight files with their header rows', function () {
    $folder = OldBmsFixture::folder();

    foreach (OldBmsFixture::FILES as $name) {
        expect($folder.'/'.$name.'.csv')->toBeFile();
    }
    expect(OldBmsFixture::FILES)->toHaveCount(8);
    expect(oldbmsfixture_lines($folder, 'people')[0])
        ->toBe('id,login,first_name,last_name,email,phone,mobile,is_active,is_group,is_deleted');
});

it('writes NULL for a null value', function () {
    $folder = OldBmsFixture::folder(['work_entries' => function (array $rows) {
        $rows[0]['attributed_user_id'] = null;

        return $rows;
    }]);

    $line = oldbmsfixture_lines($folder, 'work_entries')[1];
    expect($line)->toContain(',NULL,')
        ->and(str_getcsv($line, ',', '"', '')[3])->toBe('NULL');
});

it('applies an edit to one file and leaves the others as they are', function () {
    $folder = OldBmsFixture::folder(['lots.csv' => fn (array $rows) => array_slice($rows, 0, 1)]);

    expect(oldbmsfixture_lines($folder, 'lots'))->toHaveCount(2)
        ->and(oldbmsfixture_lines($folder, 'lot_owners'))->toHaveCount(6);
});
