# Kuwaiti / Gulf dishes: proposed catalogue additions (for review, not data)

**Status: a list for the two Kuwaiti nutritionists to review. No data PR until they have.**
Prepared 2026-12-16 for Part 2 (Kuwait) of the pre-launch work.

## How to read this

- **Already in the catalogue** (`ArabicFoodSeeder`), so not repeated here: كبسة دجاج، جريش، ثريد، تمر، رقاق بالجبنة.
- **Values are per 100 g of the dish as eaten** (cooked, with its usual oil or ghee). They are
  **estimates for a typical home recipe**, compiled the same way as the existing seeded dishes
  (see `ArabicFoodSeeder`'s header). They are not lab values, and none of them is copied from the
  sources below. A Gulf dish varies by family by ±20–30 %, mostly through ghee and oil.
- **Verify against**, in this order:
  1. the reviewing nutritionists' own recipes, weighed (best for a home dish);
  2. the Kuwaiti composite-dish analyses by Dashti, Al-Awadi and colleagues (Kuwait Institute
     for Scientific Research, early 2000s);
  3. the *Arab Food Composition Tables* (Arab Center for Nutrition, A. O. Musaiger);
  4. USDA FoodData Central for single ingredients (rice, chicken, shrimp…), already in the catalogue.
- **Allergens** use the app's groups: `wheat_gluten`, `milk_lactose`, `egg`, `fish`, `shellfish`,
  `sesame`, `tree_nuts`, `peanuts`, `soy`. "ghee → milk" means: tag `milk_lactose` if the recipe uses
  ghee or butter (most do); the reviewer decides. An empty list means *reviewed, none*; it is never
  sent as "unknown".
- **Meal slots** use the app's slots: breakfast, lunch, dinner, snack.
- **Confidence**: **M** = a common, fairly standard recipe; **L** = recipes vary a lot (sweets,
  ghee-heavy dishes): weigh a home recipe before entering.

## The list (30)

### Rice and main dishes

| # | Arabic | English | kcal | Protein g | Carbs g | Fat g | Fibre g | Allergens | Slots | Conf. |
|---|---|---|---|---|---|---|---|---|---|---|
| 1 | مچبوس دجاج | Chicken machboos | 160 | 9 | 20 | 5 | 0.8 | ghee → milk | lunch, dinner | M |
| 2 | مچبوس لحم | Lamb machboos | 185 | 10 | 19 | 7.5 | 0.8 | ghee → milk | lunch, dinner | M |
| 3 | مچبوس سمك | Fish machboos | 155 | 10 | 20 | 4 | 0.8 | fish | lunch, dinner | M |
| 4 | مربين | Shrimp rice (murabyan) | 165 | 8 | 22 | 5 | 0.8 | shellfish | lunch, dinner | M |
| 5 | مطبق زبيدي | Pomfret with rice (mutabbaq zubaidi) | 165 | 10 | 19 | 5.5 | 0.6 | fish | lunch, dinner | M |
| 6 | عيش محمّر | Sweet brown rice (eish muhammar) | 190 | 2.8 | 38 | 3.5 | 0.8 | ghee → milk | lunch | L |
| 7 | مموش | Rice with mung beans and dill | 150 | 5 | 25 | 3.5 | 2.5 | — | lunch, dinner | M |
| 8 | زبيدي مقلي | Fried pomfret | 230 | 19 | 3 | 16 | 0 | fish (+ wheat_gluten if floured) | lunch, dinner | M |

### Stews and bread dishes

| # | Arabic | English | kcal | Protein g | Carbs g | Fat g | Fibre g | Allergens | Slots | Conf. |
|---|---|---|---|---|---|---|---|---|---|---|
| 9 | هريس | Harees (wheat and meat) | 120 | 7 | 13 | 4.5 | 2 | wheat_gluten, ghee → milk | lunch, dinner | M |
| 10 | مرقوق | Marqooq (dough in vegetable-meat stew) | 115 | 6 | 13 | 4.5 | 1.5 | wheat_gluten | lunch, dinner | M |
| 11 | مطازيز | Matazeez (dough squares in stew) | 115 | 6 | 14 | 4 | 1.5 | wheat_gluten | lunch, dinner | M |
| 12 | تشريب لحم | Tashreeb (bread in meat broth) | 125 | 7.5 | 12 | 5 | 1 | wheat_gluten | lunch, dinner | M |
| 13 | مضروبة دجاج | Madhrooba (chicken-wheat porridge) | 115 | 7 | 14 | 3.5 | 1.5 | wheat_gluten, ghee → milk | lunch, dinner | M |
| 14 | صالونة دجاج | Chicken saloona (stew) | 90 | 7 | 6 | 4 | 1.5 | — | lunch, dinner | M |
| 15 | صالونة سمك | Fish saloona | 85 | 8 | 5 | 3.5 | 1.5 | fish | lunch, dinner | M |
| 16 | دقّوس | Daqqous (tomato-chilli sauce) | 50 | 1.2 | 7 | 2 | 1.5 | — | lunch, dinner | M |

### Breakfast and breads

| # | Arabic | English | kcal | Protein g | Carbs g | Fat g | Fibre g | Allergens | Slots | Conf. |
|---|---|---|---|---|---|---|---|---|---|---|
| 17 | بلاليط | Balaleet (sweet vermicelli with omelette) | 230 | 6 | 35 | 7.5 | 1 | wheat_gluten, egg, ghee → milk | breakfast | L |
| 18 | خبز رقاق | Regag bread (plain) | 330 | 10 | 70 | 1.5 | 3 | wheat_gluten | breakfast | M |
| 19 | خبز إيراني (تنور) | Iranian tannour bread | 275 | 9 | 55 | 1.5 | 2.5 | wheat_gluten (often sesame on top) | breakfast, lunch, dinner | M |
| 20 | جباب | Chebab (Kuwaiti pancakes) | 260 | 6 | 40 | 8 | 1 | wheat_gluten, egg, milk_lactose | breakfast | L |
| 21 | باجلّا | Bajilla (boiled fava beans) | 110 | 8 | 18 | 0.5 | 5 | — (see note) | breakfast, snack | M |
| 22 | نخّي | Nakhi (boiled chickpeas) | 140 | 8 | 22 | 2.5 | 7 | — | breakfast, snack | M |
| 23 | بيض بالطماط | Eggs with tomato | 140 | 8 | 4 | 10 | 1 | egg | breakfast | M |

### Sweets and drinks

| # | Arabic | English | kcal | Protein g | Carbs g | Fat g | Fibre g | Allergens | Slots | Conf. |
|---|---|---|---|---|---|---|---|---|---|---|
| 24 | لقيمات | Luqaimat (fried dough in syrup) | 330 | 4.5 | 50 | 13 | 1 | wheat_gluten | snack | L |
| 25 | قرص عقيلي | Gers ogaily (saffron-cardamom cake) | 390 | 7 | 55 | 16 | 1 | wheat_gluten, egg, milk_lactose | snack | L |
| 26 | خنفروش | Khanfaroosh (fried sweet dough) | 360 | 6 | 48 | 16 | 1 | wheat_gluten, egg | snack | L |
| 27 | بثيث | Batheeth (dates, toasted flour, ghee) | 420 | 4 | 60 | 18 | 4 | wheat_gluten, ghee → milk | snack | L |
| 28 | عصيدة | Aseeda (Gulf, flour and ghee) | 330 | 4 | 45 | 15 | 1.5 | wheat_gluten, ghee → milk | snack | L |
| 29 | ساقو | Sago pudding | 120 | 0.5 | 28 | 1 | 0.3 | — | snack | L |
| 30 | شاي كرك | Karak tea (sweetened, evaporated milk) | 65 | 2 | 10 | 2 | 0 | milk_lactose | breakfast, snack | M |

## Notes for the reviewers

- **Bajilla (fava beans)** carry no allergen tag, but fava beans are a known trigger in **G6PD
  deficiency** (favism), which is not rare in the Gulf. The app has no G6PD flag today. Should
  the nutritionists want one, that is a separate clinical feature, not a food tag.
- **Sweets (24–29) and karak tea** depend almost entirely on sugar, syrup and ghee. Weighing one
  home batch gives much better numbers than these estimates.
- **Per serving**: the app works in grams, so no serving size is proposed. If the reviewers want
  a typical portion noted (e.g. one plate of machboos ≈ 350 g), it can go in the food's notes.
- **Names**: the reviewers should confirm the spelling their patients search for (مچبوس / مجبوس,
  مربين / مربيان, قرص عقيلي / گرص). Search already folds ى→ي, ة→ه and the alef forms (`ArabicText`); چ and گ are **not** folded to ج / ك, and
  foods have no alias field. Either the data PR stores the spelling patients type (likely مجبوس) as `name_ar`,
  or a small search change folds چ→ج and گ→ك. My recommendation is the fold, so both spellings find the dish.

## What happens after review

1. The nutritionists correct the values, allergens and slots in this list (or send their weighed recipes).
2. A data PR adds the reviewed dishes to `ArabicFoodSeeder` (insert-only, `seed_key` per dish), with
   allergens set explicitly and the source recorded.
3. Cost tiers for Kuwait are set by the Kuwaiti nutritionists from the dashboard, not by the seeder.
