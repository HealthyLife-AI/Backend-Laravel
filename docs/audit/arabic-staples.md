# Arab-kitchen staples: Arabic names and missing foods (A3)

For clinical review. Counts come from the seed files in the repository, not from production (see the command at the end).

## Where the catalogue stands (seed data)

| Source | Foods | With an Arabic name |
|---|---|---|
| Curated dishes (`ArabicFoodSeeder`) | 58 | 58 |
| USDA SR Legacy (`usda_sr_legacy_foods.csv`) | 7,793 | 144 before this PR, 169 after (1.8% → 2.2%) |

So a nutritionist searching in Arabic reaches the 58 dishes and about 170 USDA foods. Everything else is English-only, and the search finds it only by its English name.

## Staples

| Staple | Status |
|---|---|
| لبنة، زعتر وزيت، مناقيش زعتر، حمص بطحينة، مجدرة، فول مدمس، تبولة، فتوش، ملوخية، بامية، تمر، زبادي، خبز عربي، جبنة عكاوي | already a curated dish |
| برغل (نيء)، طحينة، معجون سمسم، سميد، كسكس جاف | USDA row exists, **Arabic name added in this PR** |
| زعتر (طازج ومجفف)، هيل، كمون، كركم، قرفة، قرنفل، يانسون، حلبة، بهارات حلوة، جوزة الطيب، بابريكا، بذور كزبرة، كزبرة خضراء | USDA row exists, **Arabic name added in this PR** |
| ورق عنب (طازج ومعلّب)، سمن، صنوبر | USDA row exists, **Arabic name added in this PR** |
| دبس السكر (عسل أسود) | USDA «Molasses», **named in this PR**; see the note on دبس below |
| فريكة | no food at all |
| سماق | no food at all |
| قطايف | no food at all |
| شنكليش | no food at all |
| حبة البركة | no food at all |
| ماء الزهر / ماء الورد | no food at all |
| دبس الرمان، دبس العنب، دبس الخروب | no food at all (USDA has only sugar-cane molasses) |
| جبنة حلوم، جبنة نابلسية | no food at all (only عكاوي) |
| قشطة، لبن (عيران) | no clear food; USDA has only unrelated cream and yogurt rows |
| خبز صاج / شراك / كعك | no food at all (only خبز عربي) |

## Notes for the reviewer

- **دبس** means pomegranate, grape or carob molasses in the Levant, and sugar-cane molasses in some other places. The USDA row is cane molasses, so it is named «دبس السكر (عسل أسود)» and not plain «دبس».
- **زعتر** the herb (USDA thyme) is a close proxy for the wild Levantine herb, but it is not the زعتر spice mix (herb, sesame, sumac, salt). The mix is covered only through the curated dishes. Please confirm the herb label.
- The names are MSA-leaning. Dialect alternatives (e.g. «كبّة»/«كبيبة», «بندورة»/«طماطم») are not handled by this PR.
- The seeder only fills `name_ar` where it is empty, so this change never overwrites a name an admin has edited.
- The allergen tagger reads `name_ar`, so these names also help it (e.g. طحينة → sesame). A food it cannot place stays unverified.

## Foods with no row: proposal

The foods marked "no food at all" above need a nutrition source before anyone adds them. I have **not** invented values. For each, the reviewer chooses a source (a published Arab food-composition table, or a lab value) and the per-100 g values; I then add them to `ArabicFoodSeeder` with `seed_key`, allergens and `meal_slots` for review. A first batch I suggest, by how often patients eat them: فريكة, جبنة حلوم, سماق, قشطة, جبنة نابلسية, لبن/عيران.

## Count Arabic names in production (read-only)

Run this against the production database yourself. It changes nothing.

```sql
SELECT source,
       COUNT(*) AS foods,
       SUM(name_ar IS NOT NULL AND name_ar <> '') AS with_arabic_name,
       ROUND(100 * SUM(name_ar IS NOT NULL AND name_ar <> '') / COUNT(*), 1) AS percent
FROM foods
WHERE status = 'approved' AND is_private = 0
GROUP BY source;
```
