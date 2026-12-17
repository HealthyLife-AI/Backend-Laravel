<?php

namespace Tests\Feature\Foods;

use Tests\TestCase;

/** A3: the Arabic names shipped for USDA foods point at real rows, are unique, and cover the Arab-kitchen staples. */
class ArabicStaplesTest extends TestCase
{
    /** @return array<string, string> fdc_id => name_ar */
    private function names(): array
    {
        $rows = array_map('str_getcsv', file(database_path('data/usda_arabic_names.csv'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        array_shift($rows);

        return array_column($rows, 1, 0);
    }

    public function test_every_name_points_at_a_real_usda_food_once_and_is_not_empty(): void
    {
        $ids = [];
        $handle = fopen(database_path('data/usda_sr_legacy_foods.csv'), 'r');
        fgetcsv($handle);
        while (($row = fgetcsv($handle)) !== false) {
            $ids[$row[0]] = true;
        }
        fclose($handle);

        $lines = file(database_path('data/usda_arabic_names.csv'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $seen = [];
        foreach (array_slice(array_map('str_getcsv', $lines), 1) as [$id, $name]) {
            $this->assertArrayHasKey($id, $ids, "fdc_id {$id} is not a USDA food");
            $this->assertArrayNotHasKey($id, $seen, "fdc_id {$id} is listed twice");
            $this->assertNotSame('', trim($name), "fdc_id {$id} has an empty name");
            $seen[$id] = true;
        }
    }

    public function test_the_arab_kitchen_staples_have_an_arabic_name(): void
    {
        $names = $this->names();

        foreach (['170688' => 'برغل', '168604' => 'طحينة', '168820' => 'دبس', '170938' => 'زعتر', '170919' => 'هيل', '171314' => 'سمن', '168933' => 'سميد', '169699' => 'كسكس', '170923' => 'كمون', '172231' => 'كركم'] as $id => $word) {
            $this->assertStringContainsString($word, $names[$id] ?? '', "fdc_id {$id}");
        }
    }
}
