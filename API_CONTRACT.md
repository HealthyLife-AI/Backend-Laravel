# API Contract

S1-06 / S2-09. Binding contract for the backend API, for the Frontend (Web
Dashboard), Desktop (Electron), and Mobile (Flutter) roles to integrate against.
Source of truth is the `app/Http/Controllers/Api/**` code — if this doc and the
code ever disagree, the code wins; report the drift so this gets fixed.

**Contents**: [Authentication](#authentication-sprint-1) (Sprint 1) ·
[Clients](#clients-sprint-2) · [Health Profile](#health-profile-sprint-2) ·
[Body Composition](#body-composition-readings-sprint-2) ·
[Food Search](#food-search-sprint-2) · [Dashboard](#dashboard-overview-sprint-2)
(Sprint 2) · [Meal Plans](#meal-plans-sprint-3) ·
[Meal Plan Templates](#meal-plan-templates-sprint-3) ·
[Food Submission & Approval](#food-submission--approval-sprint-3) ·
[Client's Own Plan](#clients-own-plan-sprint-3) (Sprint 3) ·
**[Patient Consent](#patient-consent-br-17)** · **[Account deletion](#account-deletion-br-18)** ·
**[Patient app changes](#patient-app-changes)** (phase 1 — what the Flutter app must adapt to)

Base URL: `{APP_URL}/api/v1` (local dev default: `http://127.0.0.1:8000/api/v1`).
All requests/responses are JSON (`Content-Type: application/json`, `Accept: application/json`).

The web dashboard does **not** call these directly — it goes through a same-origin
BFF layer (`Frontend/healthylife-dashboard/src/app/api/auth/*`) that holds the
refresh token in an HttpOnly cookie. Desktop and Mobile have no such layer and call
these endpoints directly, so they own storing the refresh token themselves —
store it in the OS keychain / Electron `safeStorage` / Flutter secure storage,
never in plain prefs/localStorage.

## Patient app changes

### Pre-launch (username sign-in) — latest

**What the app must change.** Patients no longer get an activation link. The
nutritionist adds the patient with a **username**; the system generates a
password; the nutritionist sends both on WhatsApp.

| Screen | Change |
|---|---|
| **Sign in** | Send `{username, password}` to `POST /auth/login`. The username is case-insensitive and Arabic-Indic / Persian digits are converted, so send what the user typed. `{phone, password}` still works **temporarily** (remove from the app; the server path will be deleted once the app ships) |
| **First sign-in** | Nothing to call: a patient who has never signed in is `pending` and the first successful login makes them `active` |
| **Activation screen** | **Remove it.** No new invite links are issued. `healthylifeai://activate/{token}` and `POST /invites/{token}/activate` only redeem links sent before this release (they expire within 7 days) — **deprecated** |
| **Account** | The user object (login, refresh, `GET /auth/me`) carries `username` and `password_is_temporary`. While `password_is_temporary` is `true` show a gentle reminder to change the password (الحساب ← كلمة المرور); never force it. `PUT /me/password` sets it to `false` |
| **Forgot password** | Unchanged: no self-service reset. New text: «اطلب من أخصائيك إعادة تعيين كلمة المرور. سيرسل لك اسم المستخدم وكلمة مرور جديدة عبر واتساب.» The nutritionist's **reset** replaces the old sign-in link: it ends every session of the patient (their app gets `401` and goes to the sign-in screen) |
| **Meal-log dates** | `from` / `to` on `GET /me/meal-logs` are **dates in the clinic's time zone** (`SCHEDULE_TIMEZONE`, e.g. Asia/Gaza), not UTC (Part C). `recorded_at` of a reading is validated against the clinic's today |
| **Reading on a clinic day** | A reading the patient adds for a date that has a clinic reading is a **separate** `self-reported` row; the clinic row is never changed. Two readings can share a date |

Login errors are unchanged: `401` wrong username/password, `423` locked
(`locked_until`), `403 follow_up_ended`, `429` too many attempts.

### Phase 2, rest (health profile, appointments, shopping list) — latest

#### Step 1 — هدفي، أدويتي، الحساسيات

The patient **reads** the approved profile and **proposes** changes; nothing
they send takes effect until the nutritionist approves it.

| Screen | Call |
|---|---|
| Read the profile | `GET /me/health-profile` → `{goal, medications[], allergies[], proposals[]}` (proposals: the patient's own from the last 60 days, any status) |
| Propose | `POST /me/proposals` `{kind: goal\|medication\|allergy, action: add\|edit\|remove, target_id?, data}` → `201` the proposal (`status: pending`; the submitted `data` comes back as **`payload`**). Goal is always `edit` (no `target_id`). Edit/remove of a medication or allergy needs its `target_id` |
| Withdraw | `DELETE /me/proposals/{id}` while still `pending` |

`data` per kind:
- **goal**: `goal_type` (`weight_loss`, `weight_gain`, `muscle_gain`, `weight_maintenance`, `health_energy`, `medical_condition`, `other` — the patient may pick any), `target_weight_kg?`, `target_date?` (future), `activity_level?`, `training_days_per_week?` (0–7), and for `muscle_gain` only `training_level?` (`beginner`/`intermediate`/`advanced`), `training_type?` (`strength`/`cardio`/`mixed`/`sports`), `details?` (≤ 300).
- **medication**: `name` (≤ 100), `dose?` (free text), `frequency?`, `timing?` (`before`/`with`/`after`/`empty_stomach`/`any`), `reason?`, `status?` (`ongoing` default, or `until` + `until_date`).
- **allergy**: `group` (`tree_nuts`, `peanuts`, `milk_lactose`, `egg`, `wheat_gluten`, `sesame`, `fish`, `shellfish`, `soy`, or `other` + `other_text`), `class` (`confirmed_allergy`/`intolerance`/`avoid`), `note?`.

Show each pending proposal as «بانتظار اعتماد الأخصائي»; when decided the
patient gets one generic notification (`type: proposal_decided`, category
`nutritionist`, `data.proposal_id`) — re-read the profile. A medication can
carry `reviewed_at` / `review_note` from the nutritionist: show it as their
note, never as advice from the app.

**Foods now carry `allergens`** (subset of the nine groups) and
`shopping_section` everywhere a food appears (search, plan, logs). When a
plan food's `allergens` intersect the patient's approved allergy groups, show
«قد يحتوي مسبب حساسيتك» next to it.

#### Step 2 — الجدولة والمكالمات

| Call | Notes |
|---|---|
| `GET /me/appointments/slots?type=` | `type`: `follow_up` (30 min), `results_review` (30), `quick_consult` (15). → `{type, duration_minutes, timezone, video_available, days: [{date, times: [ISO 8601]}]}`; from 12 h ahead to 30 days |
| `POST /me/appointments` | `{type, starts_at (one of the times), channel: whatsapp\|phone\|video, topics?: [weight, meals, plan_change, results, medications, other], note? (≤ 300)}` → `201` |
| `PATCH /me/appointments/{id}` | `{starts_at}` reschedule |
| `DELETE /me/appointments/{id}` | cancel → the appointment with `status: cancelled` |
| `GET /me/appointments?scope=upcoming\|past` | plain array |

Appointment: `{id, type, channel, starts_at, ends_at, status (booked/cancelled/completed/no_show), topics, note, cancelled_by, cancel_reason, meeting_link (video only)}`.
**Reminders (24 h, 1 h, 5 min) are local notifications you schedule**; the
server pushes `appointment_booked`, `appointment_cancelled` /
`appointment_rescheduled` only when the nutritionist books, cancels or
changes it directly from the dashboard (category `nutritionist`,
`data.appointment_id`) — not when the patient does the same thing themselves.

#### Step 3 — قائمة التسوق

`GET /me/meal-plan` carries `shopping_section` and `allergens` per food. Build
the list in the app: sum grams per food across the plan, group by section:
`produce` خضار وفواكه، `meat_poultry_fish` لحوم ودواجن وأسماك، `dairy_eggs`
ألبان وبيض، `grains_starches` حبوب ونشويات، `legumes_nuts` بقوليات ومكسرات،
`oils_spices` زيوت وتوابل، `other` أخرى.

#### New error codes

| Code | Show (Arabic) | Way forward |
|---|---|---|
| `proposal_exists` (409) | «لديك طلب معلّق لهذا العنصر بانتظار الأخصائي.» | Wait, or withdraw it first |
| `proposal_invalid` (422) | «حدّد العنصر الذي تريد تعديله أو حذفه.» | Send `target_id` |
| `proposal_not_pending` (409) | «تمت مراجعة هذا الطلب بالفعل.» | Refresh the profile |
| `already_recorded` (409) | «هذه الحساسية مسجّلة في ملفك.» | Edit the existing one |
| `appointment_exists` (409) | «لديك موعد قادم بالفعل. يمكنك تعديله أو إلغاؤه.» | Open the upcoming appointment |
| `slot_unavailable` (422) / `slot_taken` (409) | «هذا الوقت لم يعد متاحًا، اختر وقتًا آخر.» | Reload the slots |
| `appointment_locked` (422) | «لا يمكن تعديل الموعد أو إلغاؤه قبل أقل من 12 ساعة. تواصل مع أخصائيك.» | WhatsApp `nutritionist_whatsapp` from the error |
| `video_unavailable` (422) | «مكالمات الفيديو غير متاحة مع أخصائيك حاليًا.» | Pick WhatsApp or phone |
| `appointment_closed` (409) | «هذا الموعد لم يعد قائمًا.» | Refresh the list |

#### Arabic texts for medications and allergies — ⚠️ للمراجعة السريرية

Every patient-facing label below must be checked by a nutritionist before launch.

| Key | Arabic |
|---|---|
| allergy group `tree_nuts` | المكسرات |
| `peanuts` | الفول السوداني |
| `milk_lactose` | الحليب ومشتقاته (اللاكتوز) |
| `egg` | البيض |
| `wheat_gluten` | القمح والجلوتين |
| `sesame` | السمسم |
| `fish` | السمك |
| `shellfish` | القشريات والمأكولات البحرية |
| `soy` | الصويا |
| `other` | أخرى (اكتبها) |
| class `confirmed_allergy` | حساسية مؤكدة |
| `intolerance` | عدم تحمّل |
| `avoid` | أتجنبه |
| timing `before` | قبل الأكل |
| `with` | مع الأكل |
| `after` | بعد الأكل |
| `empty_stomach` | على معدة فارغة |
| `any` | في أي وقت |
| status `ongoing` / `until` | مستمر / حتى تاريخ |
| reviewed medication | «راجعها أخصائيك» + the note |
| food warning | «قد يحتوي مسبب حساسيتك» |
| medication disclaimer (show on أدويتي) | «هذه المعلومات لمتابعة أخصائيك فقط ولا تُعد نصيحة دوائية. لا تغيّر أدويتك دون استشارة طبيبك.» |
| pending proposal | «بانتظار اعتماد الأخصائي» |

The food allergen tags are rule-based for most of the catalog; the curated
Arabic items are hand-tagged in `database/data/food_tags_curated.csv` for a
nutritionist to review.

### Phase 2, batch 1 (follow-up between sessions)

Screens: «ملاحظات الأخصائي» (notes, rating, key points, tasks), the
notifications inbox «التنبيهات», notification settings «الإشعارات», and the
edit window on meal logs and readings. Details in
[Follow-up between sessions & notifications](#follow-up-between-sessions--notifications-phase-2).

| Screen | What to call |
|---|---|
| **Nutritionist's notes** | `GET /me/reviews`: newest first, each `{id, rating, note, key_points[], tasks[{id, title, done_at}], acknowledged_at, edited_at, created_at}`. `rating` is `on_track` (على المسار) \| `small_adjustment` (تعديل بسيط) \| `review_together` (لنراجع معًا) \| `null`. A plain array, not paginated |
| **«فهمت»** | `POST /me/reviews/{id}/acknowledge` → the review. Safe to repeat. If the nutritionist edits it afterwards, `acknowledged_at` goes back to `null` and the patient gets one notification: show «فهمت» again |
| **Tasks** | `POST /me/tasks/{id}/done` to tick, `DELETE /me/tasks/{id}/done` to untick → `{id, title, done_at}`. Both safe to repeat |
| **Inbox** | `GET /me/notifications?category=&unread=1` (20 per page: `{data, meta}`), `GET /me/notifications/unread-count` → `{unread}`, `POST /me/notifications/{id}/read`, `POST /me/notifications/read-all` → `{marked}`. Each row: `{id, category, type, title, body, data, read_at, created_at, updated_at}`; sort by `updated_at` (a debounced row moves back to the top) |
| **Settings** | `GET` / `PUT /me/notification-preferences`. The **request is flat** — send any of `locale` (`ar`\|`en`), `meals`, `measurements`, `nutritionist`, `plan` (booleans), `quiet_hours_enabled`, `quiet_start`, `quiet_end` (`HH:MM`), `timezone`. **Send the device's IANA timezone** (e.g. `Asia/Gaza`) whenever the app starts or the device zone changes; until then the server uses its own. The **response is nested**: `{locale, timezone, effective_timezone, categories: {meals, measurements, nutritionist, plan}, quiet_hours: {enabled, start, end}}` |

**Inbox filters ↔ categories** (the design's chips): الوجبات = `meals`,
القياسات = `measurements`, الأخصائي = `nutritionist`, تحديثات الخطة = `plan`,
plus `system` (always on, no chip needed). `type` is one of `plan_activated`,
`plan_updated`, `follow_up_resumed`, `review_new`, `review_updated`,
`log_reminder`, `proposal_decided`, `appointment_booked`,
`appointment_cancelled`, `appointment_rescheduled`.

**Deep links** — `data` (also in every FCM push's data, as strings):
`plan_activated` / `plan_updated` → `{plan_id}` (open «خطتي»);
`review_new` / `review_updated` → `{review_id}` (open the notes screen);
`follow_up_resumed`, `log_reminder` → `{}`. FCM data also carries
`notification_id`, `category`, `type`: mark the row read when the push is
opened.

**What the server already does — don't repeat it in the app:** it drops a
push during quiet hours (the inbox row is still there), drops one in a switched-off
category, writes titles in the patient's `locale`, and never puts health
details in a push (the text is generic, the content is only in the inbox and
`GET /me/reviews`). Only the 20:00 "no meal logged yet" reminder comes from the
server. **Meal-time and weekly weigh-in reminders are local notifications
scheduled by the app**: schedule them from the same preferences (`meals`,
`measurements`, quiet hours) so the two never disagree.

**Edit window (changed).** A log or reading can be edited/deleted for 7 days
from when it **reached the server**, not from the meal's date — an entry
queued offline and synced late now gets its full week. Always show the
server's `editable_until` (logs) / `deletable_until` (readings). Moving a
log's `logged_at` is limited to **7 days from where it is now** (new code
`logged_at_move_too_far`) and still to 90 days back (`entry_too_old`);
`is_late` is recalculated after such a move.

**Same gates as the other data endpoints:** every new `/me/*` route answers
`403 follow_up_ended` while follow-up is paused, then `403 consent_required`
before consent.

**Arabic messages for the new codes:**

| Code | Show | Way forward |
|---|---|---|
| `logged_at_move_too_far` (422) | «يمكن تغيير وقت الوجبة بحد أقصى 7 أيام.» | Pick a closer date, or delete the log and add a new one |
| `log_locked` (403) | «مرّ أكثر من 7 أيام على تسجيل هذا الإدخال، فلا يمكن تعديله.» | Read-only; ask the nutritionist if it's wrong |
| `entry_too_old` (422) | «التاريخ أقدم من 90 يومًا. تأكد من تاريخ جهازك.» | Fix the device date |
| `invalid_timezone` (422) | «تعذّر قراءة المنطقة الزمنية للجهاز.» | Retry with `timezone` omitted (server default) |
| `follow_up_ended` (403) | The «انتهت المتابعة» screen | Contact the nutritionist |

### Batch A (mobile screens)

For the account, password, "my nutritionist" and "follow-up ended" screens.
Everything here is additive; the only behaviour change is that sessions can now
end early (last paragraph).

| Screen | What to call / read |
|---|---|
| **Change password** (كلمة المرور) | [`PUT /me/password`](#put-mepassword) with `current_password`, `password`, `password_confirmation`. **The response is a new token pair** — store it and replace the old one; every other session on every device ends. `422` on `current_password` (wrong) or `password` (weak, unconfirmed, or the same as the current one). `429` after 10 tries a minute |
| **Forgot password** (نسيت كلمة المرور؟) | There is **no** self-service reset for patients (no e-mail, no SMS). Show a message telling the patient to ask their nutritionist for a new sign-in link, which the nutritionist sends over WhatsApp from the dashboard. It is the **same deep link as the first invite** (`healthylifeai://activate/{token}`), opens the same activation screen and calls [`POST /invites/{token}/activate`](#post-invitestokenactivate). Activating it ends every earlier session |
| **Account** (الحساب) | `patient_code` on the user object (`GET /auth/me`, and `user` in login/refresh/activate responses), e.g. `"PT-104"` |
| **My nutritionist** (حساب الاخصائي) | [`GET /me/nutritionist`](#get-menutritionist) now also returns `bio` and `reply_hours` (free text such as «الأحد–الخميس 9–5»). Both may be `null`: hide what is missing |
| **Follow-up ended** (انتهت المتابعة) | The `403 follow_up_ended` body now carries `nutritionist.name`, `nutritionist.whatsapp_number`, `weeks_followed` and `adherence_percent` — see "Follow-up ended" in [Common shapes](#common-shapes). Build the screen from the error body: no other call works for this patient |

**Sessions can end early.** After a password change or an activated sign-in
link, every access token issued before it is refused with `401` immediately
(not only once it expires), and every refresh token is revoked. The app's
existing `401` → `/auth/refresh` → `401` → sign-in screen path covers it.

### Phase 1

Everything the Flutter app must adapt to in the phase-1 backend batch. Each
entry links to the endpoint's own section for the exact request, response and
error codes. New business rules are numbered from BR-15 (table at the end).

**Changed since the first version of this section (forgiving data entry):** the
server now accepts and marks entries instead of refusing them wherever it can.

| Before | Now |
|---|---|
| `meal_type` required on an off-plan log (`422` without it) | optional; inferred from the local time of `logged_at` when missing or unrecognised — never a `422` |
| a log or reading dated more than 7 days back: `422 entry_too_old` | accepted, returned with `is_late: true`; `422 entry_too_old` only beyond **90 days** (`max_age_days: 90`) |
| edit/delete window 48 hours; `log_locked` carried `editable_hours` | **7 days**; `log_locked` carries `editable_days` |
| — | `edited_at` on every log and reading |
| `503 consent_not_configured` possible | removed: the consent gate always has a version; `policy_url` may be `null` |

Two consequences for the app: an entry that arrives more than 7 days late is
already outside its 7-day edit window, so it is saved but locked at once (its
`editable_until` / `deletable_until` is in the past); and Dart's
`DateTime.toIso8601String()` on a local time sends **no offset**, so send
`toUtc().toIso8601String()` or append the offset yourself, or meals are filed
by UTC hours.

### 1. Breaking: the app must change before it works against this backend

- **Consent gate (BR-17).** Until the patient has accepted the current privacy
  policy, **every patient data endpoint answers `403 consent_required`** (meal
  plan, meal logs, measurements, adherence, progress, food search). After login
  the app must call [`GET /me/consent`](#patient-consent-br-17); if `required`
  is `true`, open the policy (`policy_url`) and a consent screen, and call
  `POST /me/consent` (with the `version` it showed) when the patient accepts.
  Also handle `403 consent_required` from *any* data endpoint (the policy can
  change while the app is open) by sending the patient to the same screen.
  **Not gated**: login/refresh/logout, invite activation, `GET /auth/me`,
  `GET|POST /me/consent`, `GET /me/nutritionist`, `PUT /me/fcm-token`,
  `DELETE /me/account`. `403 follow_up_ended` still wins over
  `consent_required`. The gate is always on (the server falls back to a default
  version if none is configured), so there is no "consent not configured"
  state to handle. `policy_url` can be `null` if the server has no URL for the
  policy: accept consent anyway, and show the policy screen without a link.
- **New refusal codes to handle** (match on `code`, see
  [Coded refusals](#common-shapes)):
  - `422 entry_too_old` on `POST /me/meal-logs` (`logged_at`) and
    `POST /me/measurements` (`recorded_at`) only when the entry is dated more
    than **90 days** back (`LOG_REJECT_AFTER_DAYS`): at that age the device
    clock is wrong. The offline queue must **drop** such an entry and tell the
    patient — retrying can never succeed. An entry between 7 and 90 days old is
    **accepted** and comes back with `is_late: true` (below). A replay of an
    entry the server *already saved* still returns `200`, however old it is.
  - `403 log_locked` (with `editable_days`) on editing/deleting a log or
    reading past its 7-day window: show the entry as read-only.
  - `403 consent_required` (above).
- **`weight_kg` is required on `POST /me/measurements`** (`422` on `weight_kg`
  without it, tape-only entries included; it used to be a `500`). Queue tape-only
  entries together with a weight, or ask the patient for one.
- **`POST /me/measurements` on a day that already has a reading**: once that
  day's edit window has closed, re-sending it with *different* figures is
  `403 log_locked` (the same figures still return `200`, so a replay of a saved
  entry is never an error). Within the window it updates the reading as before.

### 2. New endpoints

| Endpoint | What it is for |
|---|---|
| `PATCH /me/meal-logs/{id}`, `DELETE /me/meal-logs/{id}` | Edit (quantity, time, and meal type of an off-plan log) or delete your own meal log for **7 days** after its `logged_at` (config `LOG_EDIT_WINDOW_DAYS`). The food can't be changed. An edit sets `edited_at`. See [Editing and deleting a log](#patch-memeal-logsid-and-delete-memeal-logsid) |
| `GET /me/measurements`, `DELETE /me/measurements/{id}` | The patient's full measurement history (clinic + self-reported, oldest first); delete your own *self-reported* reading within the window. See [Measurement history](#get-memeasurements-and-delete-memeasurementsid) |
| `GET /me/adherence`, `GET /me/progress` | The patient's own adherence and progress, same bodies the nutritionist sees. The old `/clients/{id}/adherence\|progress` routes never worked for a patient token (always `404`); do not call them. See [Adherence & Progress](#get-meadherence-and-get-meprogress) |
| `GET /me/nutritionist` | Name, gender, clinic, specialty and WhatsApp number of the patient's nutritionist, for a "my nutritionist" screen. Everything but `name` can be `null` (hide what is missing). See [Nutritionist Profile](#get-menutritionist) |
| `GET /me/consent`, `POST /me/consent` | The consent screen. See [Patient Consent](#patient-consent-br-17) |
| `DELETE /me/account` | Delete my account and all my data (path in the app: **ملفي ← حذف الحساب**). Body `{"password": "…"}`; `204`, `422` on `password` if wrong/missing, `429` if tried too often, `403 follow_up_ended` for a patient whose follow-up ended. After `204` clear all local data and tokens and go to the signed-out screen. See [Account deletion](#account-deletion-br-18) |

### 3. New or changed response fields

- **`meal_type`** on every meal log (`breakfast` | `lunch` | `dinner` | `snack`;
  `null` only on an off-plan log recorded before this field existed). Sending it
  is **optional**: an on-plan log takes the plan meal; an off-plan log takes the
  value sent (case-insensitive), and without one — or with one the server
  doesn't recognise — the meal is inferred from the local time of `logged_at`
  (breakfast 05:00–10:59, lunch 11:00–16:59, dinner 17:00–22:59, otherwise
  snack). Never a `422`. **Send `logged_at` with its UTC offset**
  (`2026-10-02T08:15:00+03:00`): without one the time is read in the server's
  timezone (UTC), which files a patient's morning meal by UTC hours. The patient
  can change an off-plan log's meal type within the edit window.
- **`is_late`** on every meal log and every reading (BR-19): `true` when the
  patient entered it more than 7 days after its date. Informational — the entry
  counts like any other. Clinic readings are always `false`.
- **`edited_at`** on every meal log and every reading (BR-15): when the patient
  last changed it — a `PATCH` to a log, or re-sending a reading's day with
  different figures — or `null`. Re-sending the same values doesn't set it.
- **`editable_until`** on every meal log (ISO 8601): when its edit window closes.
  Hide edit/delete once it has passed.
- **`deletable_until`** on every reading returned to the patient (ISO 8601, or
  `null` for a clinic reading, which is never the patient's to delete).
- **`gender`** on the client's user object (`GET /auth/me`, and the `user` in
  login/refresh responses): `"male"` | `"female"` | `null`. Use it for Arabic
  grammar; fall back to a neutral form when `null`. Absent for other roles.

### 4. Nothing to call, but note

- `GET /system/ai-status`, `/system/scheduler-status` and `/system/fcm-status`
  are now **admin-only** (`403` for a patient). They were readable by any
  logged-in account. The app never needed them; make sure it doesn't call them.
- A patient whose follow-up has ended still gets `403 follow_up_ended` on
  **everything**, including consent and account deletion.

### 5. New business rules

| Rule | What it says |
|---|---|
| **BR-15** | A patient can edit or delete their own meal log, and correct or delete their own self-reported reading, for 7 days after it **reached the server** (`created_at`; `LOG_EDIT_WINDOW_DAYS`), not after its date; then `403 log_locked`. Moving a log's `logged_at` is limited to 7 days from its current value (`422 logged_at_move_too_far`) and the 90-day limit. The food of a log is never editable. Every edit is recorded in `edited_at` (its own column, not `updated_at`) and the nutritionist sees a "معدّلة" marker |
| **BR-16** | Every meal log belongs to a meal (`breakfast`/`lunch`/`dinner`/`snack`): the plan meal for an on-plan log (server-set); for an off-plan one the patient's choice, or, when none is given, the meal whose time range holds the local time of `logged_at` (configurable, default breakfast 05:00–10:59, lunch 11:00–16:59, dinner 17:00–22:59, otherwise snack). A meal type is never a reason to refuse a log |
| **BR-17** | A patient must accept the current privacy-policy version before their data endpoints open; each acceptance is recorded (version, time, IP, user agent). The version is `CONSENT_VERSION`, or a default (`2026-10-01`) when that isn't set, so the gate is always on and a missing setting never blocks the app |
| **BR-18** | A patient can delete their own account and all their data with their password; the nutritionist gets a notice with only the patient's code and the date |
| **BR-19** | A new meal log or self-reported reading **made by the patient** dated more than 7 days back (`LOG_LATE_AFTER_DAYS`) is accepted and marked late (`is_late`), and counts like any other entry in adherence, alerts and progress; the nutritionist sees a "تسجيل متأخر" marker. Only one dated more than 90 days back (`LOG_REJECT_AFTER_DAYS`) is refused, `422 entry_too_old`, as a wrong device clock. None of this applies to the nutritionist's clinic readings, which can be any past date and are never late |
| **BR-20** | The system diagnostics (`/system/*`) are for the admin only |
| **BR-21** | A patient code (`PT-<n>`) is never issued twice: each nutritionist has a counter that only goes up, even after the highest-numbered patient is deleted |

## Common shapes

**Language of the texts the server writes** (2027-01-02, additive). A text field is in the
language of `Accept-Language`: English when it asks for English, Arabic for anything else, a
missing header included, so an installed app reads what it always did. A field that ends in
`_ar` is Arabic for everyone. Where only an `_ar` field existed there is now a plain one
beside it; show that one.

| Where | Fields in the reader's language |
|---|---|
| `GET /clients/{id}/conditions`, `…/patient-tips`, `…/health-records`, `/posts/templates` | `label` of a condition or an allergy, the ready-made tips |
| `GET /me/checkins/current`, `/clients/{id}/checkins` | `questions[].label`, `options[].label`, `answers_display` |
| `GET /me/today`, `/clients/{id}/today` | `meals[].label` and `window`, `reminders[].text`, `motivation` |
| `GET /me/goal-projection`, `/clients/{id}/goal-projection` | `disclaimer` (beside `disclaimer_ar`) |
| `GET /me/weight-insight`, `/clients/{id}/weight-insight` | `text` (beside `text_ar`), and the nutritionist's `is_fallback` / `fallback_reason`, which are of the text shown. New reason: `rejected_language` |
| `POST /clients/{id}/meal-plans/{planId}/summary-suggestion` | `suggestion` and its reason (`rejected_language` here too) |
| `GET /me/notifications` | `title`, `body`; with no header, the language of the patient's app when it was sent |
| Warnings on a meal plan | `food_name_en` beside `food_name_ar` |

The weekly summary is written by a job, so it follows the language its nutritionist last used
the dashboard in ([AI Weekly Summary](#ai-weekly-summary-sprint-5--s5-03s5-04s5-05)).

**User object** (returned by register/login and `GET /me`):

```json
{
  "id": 1,
  "name": "Demo Nutritionist",
  "email": "nutritionist@example.com",
  "phone": null,
  "role": "nutritionist",
  "nutritionist_id": null,
  "avatar_url": null,
  "subscriber_id": null
}
```

`role` is one of `nutritionist` / `client` / `admin`. For a `client` the object
also carries **`gender`** (`"male"` | `"female"`, or `null`): the patient's own
gender from their health profile, `null` until one has been filled in — and
**`patient_code`** (e.g. `"PT-104"`), the code the nutritionist knows them by,
**`username`** (what they sign in with; `null` for patients added before
usernames) and **`password_is_temporary`** (`true` until they set their own
password). These keys are absent for nutritionists and admins. A nutritionist's
carries **`country`** and **`timezone`** (the clinic's zone, an IANA name; `null`
until one is known, and the clinic then runs on `SCHEDULE_TIMEZONE`). `avatar_url` is
on every user (`null` unless set, e.g. by Google sign-in).
 `nutritionist_id` is only
non-null for a `client`-role user (the nutritionist that owns them — BR-1).
`subscriber_id` is only non-null for a `client`-role user too — it's this
client's own row in `subscribers`. A patient does **not** need it to read their
own progress: use [`GET /me/adherence`](#get-meadherence-and-get-meprogress)
and `GET /me/progress`. (The `clients/{subscriber}/…` routes are the
nutritionist's; they answer `404` to a client token.) This is the only place
that id is exposed for a client who has
no meal plan yet; `GET /me/meal-plan` also carries it once a plan exists, but
returns `204 No Content` until then.

**Token pair** (returned by register/login/refresh):

```json
{
  "access_token": "eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9...",
  "refresh_token": "WpoIngUVVz7R9w2oufb2jKrcDVTsKGJn...",
  "token_type": "Bearer",
  "expires_in": 900
}
```

- `access_token`: short-lived JWT (default 900s / 15 min, `JWT_TTL`). Send it as
  `Authorization: Bearer <access_token>` on every authenticated request. It
  carries `sub` (user id), `role`, and `nutritionist_id` claims — informational
  only, never trust a decoded claim over what the API itself returns/enforces.
- `refresh_token`: opaque, single-use, rotates on every `/refresh` call (FR-05).
  Default 30-day TTL (`JWT_REFRESH_TTL`). **Reusing an already-rotated or
  already-logged-out refresh token revokes every session the user holds** —
  this is deliberate theft detection, not a bug. Never call `/refresh` twice
  in parallel with the same token (e.g. from two racing requests); serialize
  refresh calls per session.
- `expires_in`: seconds until `access_token` expires (`= JWT_TTL * 60`).

**Validation error** (any endpoint, `422`):

```json
{
  "message": "The email has already been taken. (and 1 more error)",
  "errors": {
    "email": ["The email has already been taken."],
    "password": ["The password field confirmation does not match."]
  }
}
```

Standard Laravel form-request shape. Note: a `password`/`password_confirmation`
mismatch attaches its error to the **`password`** key, not
`password_confirmation` — a Laravel `confirmed`-rule quirk, not a typo.

**Follow-up ended** (`403`, patient app): the nutritionist has archived this
patient ("إنهاء المتابعة"). Returned by `POST /auth/login` (only after the
password matched) and by **every** authenticated request made with a
`client`-role token, including an access token issued before the archive:

```json
{
  "message": "Your nutritionist has ended follow-up. Contact them to resume.",
  "code": "follow_up_ended",
  "nutritionist": { "name": "أ. ليلى حسن", "whatsapp_number": "+970599123456" },
  "weeks_followed": 12,
  "adherence_percent": 88.5
}
```

The extra keys are what the app's "follow-up ended" screen shows, and nothing
else: `nutritionist.whatsapp_number` is `null` if the nutritionist hasn't set
one (hide the WhatsApp button); `weeks_followed` is whole weeks from the
patient being added to the archive, at least 1; `adherence_percent` is the
on-plan share of all logs over that whole period, `null` if nothing was logged.
(The dashboard's `409 follow_up_ended` on nutritionist writes, below, does not
carry them.)

Match on `code`, not on `message` (the message may be reworded). Handle it by
clearing both stored tokens and showing a dedicated screen ("متابعتك مع
أخصائي التغذية متوقفة حاليًا، تواصل معه لاستئنافها") instead of the login form's
generic error. Do **not** retry and do **not** call `/auth/refresh`: every
refresh token was revoked on archive, so `/auth/refresh` answers `401`. Once the
nutritionist resumes follow-up, the patient logs in again with the same
password.

**Coded refusals** (patient app). Some refusals share an HTTP status with
ordinary errors, so the body carries a stable `code` to match on (never match
on `message`). Extra top-level keys are listed per code; a `422` also carries
the standard `errors` object pointing at the field.

| status | `code` | meaning | extra keys |
|---|---|---|---|
| 403 | `log_locked` | BR-15: the entry is past its edit window and can no longer be edited or deleted | `editable_days` |
| 403 | `consent_required` | BR-17: the patient hasn't accepted the current privacy policy | `current_version`, `policy_url` |
| 409 | `consent_version_mismatch` | `POST /me/consent` named a version that is not the current one | `current_version` |
| 422 | `entry_too_old` | BR-19: a new entry (`POST /me/meal-logs`, `POST /me/measurements`) is dated more than 90 days back — a wrong device clock (7–90 days old is accepted and marked late) | `max_age_days` |

**Rate limiting** (`429`, register/login: 10 req/min, refresh: 20 req/min, per IP):

```json
{ "message": "Too Many Attempts." }
```

Also sets a `Retry-After` header (seconds).

Every other endpoint shares one per-user limit (per IP when signed out):
**120 requests a minute**, or **600 for a nutritionist** (the dashboard's
patient page alone makes about 26 calls; `API_RATE_NUTRITIONIST_PER_MINUTE`).
The paid and sensitive routes keep their own lower limits listed with them.

---

## Authentication (Sprint 1)

## `POST /auth/register`

Nutritionist self-registration only (FR-01). Client accounts are never created
here — a nutritionist creates them via invite link (Sprint 2, US-02).

**Request**

```json
{
  "name": "Jane Nutri",
  "email": "jane@example.com",
  "password": "Passw0rd!",
  "password_confirmation": "Passw0rd!"
}
```

| Field | Rules |
|---|---|
| `name` | required, string, max 255 |
| `email` | required, string, valid email, max 255, unique |
| `password` | required, matches `password_confirmation`, min 8 chars, mixed case, at least one number |
| `terms_version` | optional, `Y-m-d`: the "Last updated" date of the terms shown on the sign-up screen (FE-01). Stored with the time of sign-up; omitted = nothing recorded |
| `timezone` | optional: the browser's own zone (`Europe/London`), which the clinic starts in. Never a reason to refuse: an unknown name, an offset (`GMT+3`) or `UTC` is left out, as if not sent |

**201 Created** — User object + token pair (flattened into one object, `user` nested):

```json
{
  "user": { "id": 4, "name": "Jane Nutri", "email": "jane@example.com", "phone": null, "role": "nutritionist", "nutritionist_id": null, "subscriber_id": null },
  "access_token": "...",
  "refresh_token": "...",
  "token_type": "Bearer",
  "expires_in": 900
}
```

**422** — validation (see Common shapes). No other error case.

---

## `POST /auth/login`

Body, one of:

- patients: `{ "username": "sara.k", "password": "…" }` — case-insensitive after
  normalising (trim, lower-case, Arabic-Indic digits);
- nutritionists and admins: `{ "email": "…", "password": "…" }`;
- **temporary**, until the patient app ships username login:
  `{ "phone": "+970599123456", "password": "…" }`. A phone is unique per
  nutritionist only, so the password is checked against every account with
  that number, and a wrong password counts as a failed attempt on each.

The first successful sign-in of a `pending` patient makes them `active`.
Rate limits: 10 a minute per address and account, and 60 a minute per address.
Errors and the 5-failure lockout (`423`) are as before.

**200 OK** — same body shape as register's 201 (no `password_confirmation` involved).

**401 Unauthorized** — wrong password OR unknown username/email/phone. Deliberately identical
either way, to avoid leaking which one was wrong:

```json
{ "message": "These credentials do not match our records." }
```

**423 Locked** — 5 consecutive failed attempts (FR-04). Correct password is
*also* rejected with this while locked:

```json
{ "message": "Account is locked due to too many failed login attempts.", "locked_until": "2026-09-06T12:15:00+00:00" }
```

`locked_until` is ISO 8601 UTC. Show a countdown/retry time to the user rather
than a generic error.

**403 Forbidden** `follow_up_ended` — correct password, but the nutritionist has
ended this patient's follow-up. See "Follow-up ended" in Common shapes. A wrong
password still gets the generic `401`, so the archive is never revealed to
someone who doesn't know the password.

**422** — missing identifier (`username`, `email` or `phone`) or `password`.
**429** — too many attempts (limits above).

---

## `POST /auth/refresh`

**Request**

```json
{ "refresh_token": "WpoIngUVVz7R9w2oufb2jKrcDVTsKGJn..." }
```

**200 OK** — new token pair (no `user` key — see below):

```json
{ "access_token": "...", "refresh_token": "...", "token_type": "Bearer", "expires_in": 900 }
```

`GET /auth/me` gets you the user object if you need it after a refresh (e.g. on
app cold-start with only a stored refresh token) — one extra call, but avoids
`/refresh` doing two jobs.

**401 Unauthorized** — one of two messages, both mean "start over, send the user
to login":

```json
{ "message": "Refresh token is invalid or has expired." }
```

```json
{ "message": "Refresh token was already used. All sessions have been revoked as a precaution." }
```

**422** — missing `refresh_token`.

Parallel or retried refreshes with the same token within
`JWT_REFRESH_GRACE_SECONDS` (30 s) all get the **same** new pair, so it does not
matter which response the client stores (BE-09). Reuse outside that window
also invalidates the access tokens already issued, not only the refresh tokens.

---

## `POST /auth/logout`

**Request**

```json
{ "refresh_token": "WpoIngUVVz7R9w2oufb2jKrcDVTsKGJn..." }
```

**200 OK** — always, whether or not the token was still valid (idempotent —
logging out twice, or logging out an already-expired session, is not an error):

```json
{ "message": "Logged out." }
```

Revokes only *this* session's refresh token. The already-issued access token
keeps working until its own short TTL expires — there's no server-side access-
token revocation (it's stateless by design); a client should discard it locally
immediately on logout regardless.

**422** — missing `refresh_token`.

---

## `GET /auth/me`

**Request**: no body. Requires `Authorization: Bearer <access_token>`.

**200 OK** — the User object (see Common shapes), unwrapped (no `data` envelope).

**401 Unauthorized** — missing, malformed, expired, or otherwise invalid access
token:

```json
{ "message": "Unauthenticated." }
```

An expired access token here means: call `/auth/refresh` with the stored
refresh token, then retry with the new access token. If refresh also fails,
the session is over — send the user to login.

An access token issued **before** the user's sessions were ended (a password
change, or an activated sign-in link) is also `401`, even if not yet expired.

---

## `PUT /me/password`

Change one's own password. Any role. Requires `Authorization`. Throttle: 10/min
(like login).

**Request**

```json
{ "current_password": "OldPass123", "password": "NewPass456", "password_confirmation": "NewPass456" }
```

`password`: at least 8 characters, upper and lower case, a number (same rule as
invite activation), confirmed, and different from `current_password`.

**200 OK** — the full auth response (`user`, `access_token`, `refresh_token`,
`token_type`, `expires_in`), same shape as login. **Store the new pair**: every
earlier access and refresh token of this user, this device's included, stops
working at once.

**422** — `current_password` wrong, or `password` fails the rules above.
**429** — too many attempts.

## `POST /auth/google`

"Continue with Google" for nutritionists. The client obtains a Google OAuth
**access token** (Google Identity Services token client, scopes
`openid email profile`) and posts it; the API verifies it with Google
(`tokeninfo` must report this app's `GOOGLE_CLIENT_ID` as `aud` and a
verified e-mail), then signs the person in — matching by Google id, then by
verified e-mail, else creating a new nutritionist. Throttle: 10/min.

Request: `{ "access_token": "ya29....", "terms_version": "2026-12-16", "timezone": "Europe/London" }` (`terms_version` optional, as on register; recorded for a nutritionist when it differs from the one already stored. `timezone` optional, as on register; used only when this creates the account).
Response `200`: same body as `POST /auth/login`.
Errors: `401` token rejected · `403` `follow_up_ended` (the e-mail belongs to a
patient whose follow-up has ended; see Common shapes) · `423` account locked ·
`503` server has no `GOOGLE_CLIENT_ID`.

## `POST /auth/forgot-password`

Sends a reset e-mail whose link opens the web dashboard at
`{FRONTEND_URL}/{locale}/reset-password?token=…&email=…`. Always `200`, whether
or not the address has an account. Throttle: 5/min per IP, plus the broker's
60 s per-address throttle.

Request: `{ "email": "…", "locale": "ar" | "en" }` (locale optional, default `ar`).

## `POST /auth/reset-password`

Request: `{ "email", "token", "password", "password_confirmation" }` — same
password policy as registration. `200` on success (every refresh token the
user held is revoked); `422` with a `message` for an invalid/expired token or a
weak password. Throttle: 10/min.

## Clients (Sprint 2)

Everything below requires `Authorization: Bearer <access_token>` for a
**nutritionist**-role user (`permission:clients.manage` / `health_profile.manage`
— PRD §2.2). A client-role or admin-role token gets **403 Forbidden**. Every
list/read/write is scoped to the calling nutritionist's own clients — another
nutritionist's client ID returns **404**, never 403 (it never confirms the ID
belongs to someone else).

**Subscriber object** (a "client" in every screen — `Subscriber` is the
internal model name, the API and UI both say "client"):

```json
{
  "id": 12,
  "code": "PT-101",
  "name": "Sara Ahmad",
  "phone": "0501234567",
  "goal": "weight_loss",
  "status": "pending",
  "archived_at": null,
  "adherence_status": null,
  "last_logged_at": null,
  "last_active_at": null,
  "activity": "none",
  "created_at": "2026-09-06T09:54:30+00:00"
}
```

- `goal`: one of `weight_loss` / `weight_gain` / `weight_maintenance` / `health_monitoring`.
- `status`: `pending` (invited, not yet activated) or `active`. This is invite
  lifecycle only. Ending follow-up does not change it (see `archived_at`), so
  resuming restores it as it was.
- `archived_at`: ISO 8601 when the nutritionist ended follow-up
  ([`POST /clients/{id}/archive`](#post-clientsidarchive)), `null` while the
  patient is followed up.
- `adherence_status`: `stable` / `declining` / `stopped_logging` / `null`.
  Stored, not computed per request: rewritten on every meal log and for
  every active client by the 06:00 daily run (see "Client status fields"),
  so it matches that morning's alerts. `null` means it has never been
  computed for that client — never fabricated to look populated. It describes DIRECTION, not level
  (BR-14); see "Status is direction, not level".
- `last_active_at`: when the patient last used the app or its website, to about
  15 minutes: their newest session token, or `last_logged_at` when that is
  later (a password reset by the nutritionist deletes the tokens). No address
  or device is sent. `null` when neither exists.
- `activity`: what that says, with the limits the admin's list has for
  nutritionists: `active` (within 7 days), `away` (8 to 30 days ago), `stopped`
  (longer ago) or `none` (`last_active_at` is `null`). It is about using the
  app; `adherence_status` is about logging meals.

### `POST /clients`

Add a client (FR-02): name, phone, **username** and goal. The system
generates the password; **no invite link** (Part A).

**Request**

```json
{ "name": "Sara Ahmad", "phone": "+970599123456", "username": "sara.k", "goal": "weight_loss" }
```

`username` is **optional**: omit it (or send it empty) and the system generates
one from the patient's code, e.g. `pt104.k7m2` (letters and digits without
look-alikes). The generated name comes back in `credentials.username` like a
typed one.

```json
{ "name": "Sara Ahmad", "phone": "+970599123456", "goal": "weight_loss" }
```

- `phone`: stored in **international format** (`+970599123456`). Spaces,
  dashes, dots, brackets and Arabic-Indic digits are cleaned; a leading `00`
  becomes `+`; a local number without a country code is `422`. Unique **per
  nutritionist**, not globally (BR-1). Numbers saved before this rule are left
  as they were (they can differ in format from a new one: look for duplicates
  by hand).
- `username` (optional): trimmed, lower-cased, Arabic-Indic / Persian digits converted;
  then 3–30 characters of `a-z 0-9 . _ -`, starting with a letter or digit.
  Unique across **all** users (login is global). `422` on `username`: «This
  username is taken.» (nothing more), or a message about Arabic letters / the
  format. There is no availability endpoint on purpose (it would let anyone
  list usernames).
- `goal`: one of the 7 structured types `weight_loss`, `weight_gain`,
  `muscle_gain`, `weight_maintenance`, `health_energy`, `medical_condition`,
  `other` (`health_monitoring` is still accepted and read as `health_energy`).
  Saved as the patient's goal; `client.goal` (the legacy 4-value column the
  milestone alert reads) follows it: `muscle_gain` → `weight_gain`;
  `health_energy`, `medical_condition`, `other` → `health_monitoring`.

`code` (`PT-101`, `PT-102`, …) comes from a per-nutritionist counter that only
goes up (BR-21), allocated under a row lock: a code is **never reused**.

**201 Created**

```json
{
  "client": { "id": 12, "code": "PT-101", "name": "Sara Ahmad", "phone": "+970599123456", "username": "sara.k", "goal": "weight_loss", "goal_type": "weight_loss", "status": "pending", "adherence_status": null, "last_logged_at": null, "created_at": "..." },
  "credentials": { "username": "sara.k", "password": "Kd7mZp3Rtq" }
}
```

`credentials.password` is returned **once**, by this call only: 10 characters
without look-alikes (no `0 O o 1 l I`), with an upper-case letter, a lower-case
letter and a digit. Only its hash is stored; it is never logged and never
returned again. `status` is `pending` until the patient first signs in.
The client object carries `goal_type` (the 7-type goal, `null` if none) next to
the legacy `goal`; the dashboard shows `goal_type` when present.

**422** — validation (duplicate phone for this nutritionist, taken/invalid
`username`, invalid `goal`).

### `GET /clients`

List/filter/search (FR-06), paginated (Laravel's standard `data`/`links`/`meta`
envelope).

| Query param | Values |
|---|---|
| `status` | `pending` \| `active` |
| `adherence` | `stable` \| `declining` \| `stopped_logging` |
| `search` | matches client name or code, **prefix only** (`"sar"` matches "Sara", not "Ansara") |
| `archived` | `1` / `true`: only archived patients. Omitted or `0`: only patients still followed up (the default roster never mixes the two) |
| `pending_proposals` | `1` / `true`: only patients with profile proposals awaiting approval (each row carries `pending_proposals_count`) |
| `per_page` | 1–100, default 20 |

### `GET /clients/{id}`

Single client, same shape as the `client` object above, plus a `consent`
object (BR-17) — what the patient last accepted, so the nutritionist can see it
on the patient page. Works for archived patients too.

```json
{
  "id": 12, "code": "PT-101", "...": "...",
  "consent": {
    "accepted_version": "2026-10-01",
    "accepted_at": "2026-10-02T09:15:00+00:00",
    "current_version": "2026-10-01",
    "up_to_date": true
  }
}
```

`accepted_version` / `accepted_at` are `null` if the patient never accepted.
`up_to_date` is `false` when the current version differs from what they
accepted (or they never did). The IP
and user agent that were recorded are never sent to the dashboard. The roster
(`GET /clients`) does not carry `consent`.

### `DELETE /clients/{id}`

Permanently deletes the patient: their login account and, through the database
cascades, their health profile, measurements, plans, logs, alerts, AI
summaries and invites. Irreversible. Works on archived patients too.

**204 No Content** · **404** — not your client.

The patient can do the same to themselves from the app:
[`DELETE /me/account`](#account-deletion-br-18) (same deletion; that route also
leaves the nutritionist a notice, this one does not).

### `POST /clients/{id}/archive`

End follow-up ("إنهاء المتابعة"). Idempotent: archiving an archived patient
changes nothing and keeps the original `archived_at`. Every record is kept.
From this moment the patient:

- is left out of `GET /clients` (use `?archived=1`), the dashboard counts and
  the admin overview's active count;
- gets no daily alerts, no evening log reminder and no weekly AI summary;
- can't log in or use the patient app (`403 follow_up_ended`); all of their
  refresh tokens are revoked and any unused invite link is invalidated;
- can't be changed: the write endpoints below answer `409 follow_up_ended`
  until follow-up resumes. Every read endpoint keeps working.

**200 OK**

```json
{ "client": { "id": 12, "status": "active", "archived_at": "2026-09-29T08:10:00+00:00", "...": "..." } }
```

**404** — not your client.

### `POST /clients/{id}/resume`

Resume follow-up ("استئناف المتابعة"). Idempotent. Clears `archived_at`; the
patient is back in the roster, the jobs and the counts, and can log in again
with their existing password.

**200 OK**

```json
{ "client": { "id": 12, "status": "active", "archived_at": null, "...": "..." } }
```

No invite is issued any more (it used to be, for a patient who had never
activated): that patient still has the credentials they were sent, or gets
new ones from `POST /clients/{id}/reset-password`.

**404** — not your client.

### `POST /clients/{id}/reset-password`

Replaces `POST /clients/{id}/sign-in-link` (**removed**). A new generated
password for a patient who can't sign in; the nutritionist sends it on
WhatsApp. Dashboard button «إعادة تعيين كلمة المرور».

**Request** (optional body): `{ "username": "sara.k" }`. It may be
sent to change the username. Same rules and `422` as on create. **Optional even for a
patient with no username yet**: one is then generated (`pt104.k7m2`).

**200 OK**

```json
{ "username": "sara.k", "password": "Hq4TnW8cBe" }
```

The password is returned only by this call. It ends **every** session of the
patient (access tokens at once, refresh tokens revoked), clears a lockout,
voids any unused old invite link and sets `password_is_temporary: true`.
**404** — not your client. **409 `follow_up_ended`** — resume follow-up first.
Throttled per nutritionist (20 a minute).

### Writes refused while follow-up has ended

`409 Conflict` on these routes when the patient is archived:

- `PUT /clients/{id}/health-profile`
- `POST /clients/{id}/body-composition-readings`
- `POST /clients/{id}/meal-plans`, `PUT /clients/{id}/meal-plans/{planId}`,
  `POST /clients/{id}/meal-plans/{planId}/activate`,
  `POST /clients/{id}/meal-plans/ai-draft`
- `POST /meal-plan-templates/{templateId}/apply/{subscriberId}`

```json
{
  "message": "Follow-up with this client has ended. Resume follow-up to make changes.",
  "code": "follow_up_ended"
}
```

Another nutritionist's patient still gets `404` here, never this `409`.

### `POST /invites/{token}/activate` — deprecated

**Deprecated (Part A):** no new invites are issued; this only redeems tokens already sent (they expire within 7 days). It also marks the patient active and sets `password_is_temporary: false`.

**Public — no `Authorization` header.** FR-03: the client sets their password
and is logged in immediately, same token shape as login/register.

**Request**

```json
{ "password": "ClientPass1!", "password_confirmation": "ClientPass1!" }
```

**200 OK** — full auth response (`user`, `access_token`, `refresh_token`,
`token_type`, `expires_in`) — see Common shapes. `user.role` is `"client"`.

**422** — the token doesn't exist, is expired, or was already used:

```json
{ "message": "This invite link has already been used." }
```

---

## Health Profile (Sprint 2)

One profile per client (FR-07/FR-09). `PUT` is an upsert — first call creates
it (**201**), every later call updates it (**200**); same request/response
shape either way.

### `GET /clients/{id}/health-profile`

**200 OK** with the profile object below, or **204 No Content** if the client
has none yet (not an error — just means the form hasn't been filled in).

### `PUT /clients/{id}/health-profile`

**Request** — every field required, even on an update (it's edited as one form,
not partially patched):

```json
{
  "weight_kg": 82, "height_cm": 170, "age": 29, "gender": "female", "activity_level": "light",
  "health_conditions": ["مقاومة أنسولين"],
  "medications": [{ "name": "Levothyroxine", "dose": "50mcg", "schedule": "morning, fasting" }],
  "allergies": ["Peanuts"],
  "food_preferences": ["Vegetarian breakfast"],
  "surgery_history": null, "lab_notes": null, "nutritionist_notes": null
}
```

- `gender`: `male` \| `female` (Mifflin-St Jeor needs the binary constant).
- `activity_level`: `sedentary` \| `light` \| `moderate` \| `active` \| `very_active`.
- `health_conditions` / `allergies` / `food_preferences`: arrays of plain strings.
- `unmapped_conditions` (response, nutritionist only): the `health_conditions` written as free text before
  conditions were ticked from a list. `[]` once one is ticked: `health_conditions` is then only their copy.
- `medications`: array of `{ name, dose?, schedule? }` — only `name` is required per entry.

**200/201** — the saved profile, with `daily_calorie_needs` freshly computed
(FR-11, Mifflin-St Jeor × activity multiplier — never a stale cached number):

```json
{
  "weight_kg": 82, "height_cm": 170, "age": 29, "gender": "female", "activity_level": "light",
  "health_conditions": ["مقاومة أنسولين"], "medications": [{"name": "Levothyroxine", "dose": "50mcg", "schedule": "morning, fasting"}],
  "allergies": ["Peanuts"], "food_preferences": ["Vegetarian breakfast"],
  "surgery_history": null, "lab_notes": null, "nutritionist_notes": null,
  "daily_calorie_needs": 2168,
  "updated_at": "2026-09-06T09:56:45+00:00"
}
```

**422** — validation (bad `gender`/`activity_level` enum value, out-of-range
`weight_kg`/`height_cm`/`age`, malformed `medications` entry).

---

## Body Composition Readings (Sprint 2)

FR-10: one row per visit — a history, never overwritten. `weight_kg` is
captured on every reading (it's also the series the weight-trend chart plots).

### `GET /clients/{id}/body-composition-readings`

**200 OK** — a plain array (not paginated — a client's full history is small),
newest first:

```json
[
  { "id": 9, "recorded_at": "2026-09-01", "weight_kg": 80, "body_fat_percent": 23.5, "muscle_mass_kg": null, "water_percent": null, "waist_cm": null },
  { "id": 3, "recorded_at": "2026-08-01", "weight_kg": 82, "body_fat_percent": null, "muscle_mass_kg": null, "water_percent": null, "waist_cm": null }
]
```

### `POST /clients/{id}/body-composition-readings`

**Request** — only `recorded_at` and `weight_kg` are required, the rest are
whatever the device/visit actually captured:

```json
{ "recorded_at": "2026-09-06", "weight_kg": 82, "body_fat_percent": 30.5, "waist_cm": 85 }
```

`recorded_at` must not be in the future, but may be **any past date**: the
late/too-old rules (BR-19) apply only to entries the *patient* makes, so a
nutritionist can enter clinic readings from paper records when onboarding a
patient, and they are never marked late. Missing `weight_kg` is `422`. **201 Created** with the saved reading.

---

## Food Search (Sprint 2)

FR-25. Requires only `Authorization: Bearer <access_token>` — any authenticated
role, no specific permission (it's read-only reference data, not client data).

### `GET /foods/kitchen` · `PUT /foods/{id}/kitchen` · `DELETE /foods/{id}/kitchen`

«مطبخي»: the foods a nutritionist has starred (`foods.suggest` permission, so not a patient: `403`). `GET` is a paginated list of her approved kitchen foods, most recently starred first. `PUT` stars a food (idempotent; only an approved food, else `404`) and `DELETE` unstars it; both return `{ "food_id": 7801, "in_kitchen": true }` (`false` after `DELETE`). A kitchen is private to its nutritionist: nobody else's search is ranked by it.

### `POST /foods/private`

"Add my food" (`foods.suggest`, same body as `POST /foods`; the glycemic index, sodium and cost suggestions are ignored). Returns `201` with the food, already `approved` and `"is_private": true`, submitted by her, and in her kitchen. A private food is usable at once and exists only for her and her patients: it is absent from every other nutritionist's and patient's search, plans, meal log, food preferences, allergen check and shopping list (validation says `422`), from the admin food list and the exports, and from AI drafts unless `only_kitchen` is set. Allergens are tagged on create; a food the rules cannot place keeps `allergens: null` (unverified), never `[]`. If a patient moves to another nutritionist, a private food that is already in one of that patient's plans or meal logs stays **readable** (read-only) to the patient and to the patient's current nutritionist; only the owner can find it in search, star it or use it in new plans (`422` otherwise). A plan that already contains such a food may keep it when edited (`PUT`); it cannot be added to any other plan. `POST /foods` is unchanged: it suggests the food for the shared catalogue and keeps the admin review. Every food resource gains `is_private` (boolean).

### Recipes: `GET/POST /recipes` · `GET/PUT/DELETE /recipes/{id}`

Nutritionist only (`foods.suggest`; a patient gets `403`; another nutritionist's id is `404`). Body of `POST` and `PUT` (a `PUT` replaces the whole recipe): `name`, `servings` (1-50), `cooked_weight_g` (optional), `instructions` (list of steps), `tags`, `ingredients[] {food_id, quantity_g, note?}` (1-40; each food must be usable by her, as for a plan). The response (`201` / `200`) carries `id`, `food_id` (the recipe's own private food, usable in plans like any food), `servings`, `cooked_weight_g`, `grams_loggable` (true only with a cooked weight: otherwise the recipe is logged in servings only), `instructions`, `tags`, `version`, `archived`, `ingredients[] {id, food_id, name_ar, name_en, quantity_g, note, calories, allergens}` and `nutrition {per_100g, per_serving, allergens, unverified}`. Values are computed from the ingredients: per serving = totals / servings; per 100 g over the cooked weight when set, else the raw weight. `allergens` is the union of the ingredients'; **one ingredient with unknown allergens makes it `null` and `unverified: true`**, never `[]`. `DELETE` archives (`204`): the recipe leaves the list (`?archived=1` lists archived ones) and the food search, plans that use it keep working. `GET /recipes` is paginated.

The allergen check (`POST /clients/{id}/meal-plans/allergen-check`, and plan activation and edit) checks a recipe ingredient by ingredient: a conflict gains `ingredients: [{food_id, name, groups, match, severity}]` naming what matched, and a free-text allergy is matched against each ingredient's name, not only the recipe's.

### Recipe versions: `PUT /recipes/{id}` on a recipe in use, `POST /recipes/{id}/update-plans`

When a plan or a meal log already uses the recipe, `PUT` does not change it: it creates a **new recipe** (new `id` and new `food_id`, `version` + 1, linked to the old one) and answers `201` with it (a recipe nobody uses is still edited in place, `200`). The old version is archived and plans and logs keep pointing at it, unchanged. `POST /recipes/{new_id}/update-plans` (nutritionist, owner) moves the draft and active plans that use an older version onto this one and re-runs the allergen check per plan: it returns `{updated: n, needs_review: [{meal_plan_id, subscriber_id}]}`. A plan whose allergen result is unchanged keeps its acknowledgement (refreshed); one where the edit added a conflict nobody acknowledged is listed in `needs_review` and shows the usual unacknowledged-conflict state.

### Recipe on a plan item, `is_recipe`, `GET /foods/{food}/recipe-photo`

All additive. A plan item (`meals[].items[]`, alternatives too) gains `recipe`: `null` for an ordinary food, else `{id, name, servings, cooked_weight_g, grams_loggable, instructions[], photo_url, ingredients[{name_ar, name_en, quantity_g, note}]}`. It is read through the item's food, so the patient sees it (private ingredients named too) for as long as the food is in their plan or logs, including after a transfer. `grams_loggable: false` means log it in servings only: do not offer the grams screen. `photo_url` is `null` or the authenticated `GET /foods/{food}/recipe-photo` (JPEG; `404` for anyone who cannot see the food). Food search results gain `is_recipe` (bool).

### Servings-only recipes: `grams_loggable`, `serving_g`, `servings` on logs

Additive. A food object gains `grams_loggable` (bool; `true` for an ordinary food and for a recipe with a cooked weight, `false` for a recipe without one; `null` when not known) and `serving_g` (a recipe only: one serving in grams of the recipe's own basis). The app never offers a recipe with `grams_loggable: false` the grams screen. `POST /me/meal-logs` and `PATCH /me/meal-logs/{id}` accept `servings` (0.25-20) for a recipe food: the server stores `quantity_grams = servings × serving_g`, so every existing log, nutrition and edit path is unchanged. `servings` on an ordinary food is `422`. `quantity_grams` still works for a recipe (older apps, plan logs).

### Recipe photo: `POST/GET/DELETE /recipes/{id}/photo`

Owner only (another nutritionist: `404`). `POST` multipart, field `photo` (jpg/png/webp, up to 8 MB; else `422`): the server resizes it to at most 1024 px on the long side and re-encodes it as JPEG (metadata stripped), on its own private disk (`recipes`, not the medical-reports disk). It returns the recipe with `has_photo: true` (new, additive field). `GET` streams the JPEG (authenticated, `Cache-Control: private`), `404` when none. `DELETE` removes it (`204`). Patient-facing photo access arrives with the meal-plan recipe object.

### `GET /foods/search`

| Query param | Values |
|---|---|
| `q` | required, 2–255 chars — a **substring** match on either name, ranked: the term as a whole word first, then names starting with it, then words starting with it, then anywhere. A search word ending in `ه` or `ا` also matches the other ending (`تونة` finds `تونا`) |
| `q` in English | also by its **words**, whole, in any order, singular or plural: `rye bread` finds "Bread, rye", `strawberry` finds "Strawberries, raw"; the last word may be half typed. A British word also stands for the library's own (`courgette`, `beef mince`, `semi-skimmed milk`: `config/food_words.php`). With several words, a food whose name opens with one of them ("Rice, brown") comes before one that only mentions them ("Snacks, brown rice chips"). An Arabic search is not affected |
| `per_page` | 1–50, default 20 |
| `kitchen` | optional boolean: only the foods in the nutritionist's kitchen («مطبخي») — hers, or for a patient their nutritionist's |

A food in the viewer's kitchen (hers, or her patient's nutritionist's) is listed before every other food; relevance orders each group. Every food carries `in_kitchen` (boolean, additive).

Searches both `name_en` and `name_ar` as a substring, best matches first
(`"salmon"` lists "Fish, salmon, …" before "Salmonberries"; `"حمص"` matches
"حمص بطحينة"). Only
`status = "approved"` foods are returned — a nutritionist's own pending
submission never shows up in search results for anyone (BR-5), themselves
included, until an admin approves it.

**200 OK** — paginated:

```json
{
  "data": [
    { "id": 7801, "name_en": "Hummus", "name_ar": "حمص بطحينة", "source": "admin", "calories_per_100g": 166, "protein_g_per_100g": 7.9, "carbs_g_per_100g": 14.3, "fat_g_per_100g": 9.6, "fiber_g_per_100g": 6 }
  ],
  "links": { "...": "..." },
  "meta": { "...": "..." }
}
```

`source` is `usda` (SR Legacy import, English only), `admin` (curated Arabic
layer, both languages), or `nutritionist` (a submission — never appears here
until approved; see [Food Submission & Approval](#food-submission--approval-sprint-3)
for how one gets there, added in Sprint 3).

**422** — `q` missing or shorter than 2 characters.

---

## Dashboard Overview (Sprint 2)

### `GET /dashboard/overview`

F-2 stat cards, for the calling nutritionist only. `permission:clients.manage`.

**200 OK**

```json
{
  "total": 3, "active": 2, "pending": 1,
  "stable": 1, "declining": 1, "stopped_logging": 0,
  "not_logged_today": 2,
  "archived": 0
}
```

Every count except `archived` covers only patients still followed up;
`archived` is the number whose follow-up has ended.

`stable`/`declining`/`stopped_logging` count clients by the DIRECTION of
their adherence (BR-14), not by where they sit against a threshold. A client
whose status has not been recomputed since the S4-03 rework counts toward
none of the three rather than being defaulted into one.

---

## Meal Plans (Sprint 3)

S3-01/S3-02/S3-04/S3-07 / FR-12–FR-16, BR-4, BR-6, BR-10. `permission:plans.manage`
on every endpoint below except the client's own view (separate section).

**Alternatives (BR-4)**: an alternative is a meal item that references its
planned item via `parent_item_id`; a planned item has none. The request/response
shape nests alternatives under the item they belong to (`items[].alternatives`)
— you're never asked for a raw `parent_item_id` yourself, there's nothing to
point one at yet when you're creating a plan from scratch.

**Status (BR-6/BR-10)**: `draft` → `active` → `archived`. Only `POST
.../activate` ever moves a plan to `active` — creating one (by hand or via
`ai-draft`) always produces a `draft`. Activating a plan archives whatever plan
was previously `active` for that same client; a client has exactly one active
plan.

**Request body** (`POST`/`PUT`):

```json
{
  "start_date": "2026-09-15",
  "meals": [
    {
      "name": "breakfast",
      "day_index": null,
      "items": [
        {
          "food_id": 12,
          "quantity_grams": 200,
          "alternatives": [
            { "food_id": 45, "quantity_grams": 150 }
          ]
        }
      ]
    }
  ]
}
```

- `name`: one of `breakfast` / `snack` / `lunch` / `dinner`.
- `day_index`: `null` for a meal that repeats every day (the common case), or
  `0`–`6` (Monday–Sunday) for one specific day of a weekly plan.
- `food_id` (planned item and every alternative): must be an **approved** food
  — a pending or rejected food is rejected with a `422` the same way a
  nonexistent one is.
- `PUT` fully replaces the plan's meals/items (PRD F-4: edited as one whole
  form) — it is not a patch. Omitting a meal that existed before deletes it.

### `GET /clients/{id}/meal-plans`

**200 OK** — every plan (any status) for this client, newest first, as an
array of the response shape below.

### `POST /clients/{id}/meal-plans`

**201 Created** — the shape every meal-plan endpoint returns:

```json
{
  "id": 8,
  "subscriber_id": 3,
  "is_template": false,
  "is_ai_draft": false,
  "is_ai_fallback": false,
  "name": null,
  "start_date": "2026-09-15",
  "status": "draft",
  "activated_at": null,
  "meals": [
    {
      "id": 21,
      "name": "breakfast",
      "day_index": null,
      "macros": { "calories": 400, "protein_g": 20, "carbs_g": 40, "fat_g": 10 },
      "items": [
        {
          "id": 55,
          "food": { "id": 12, "name_en": "Grilled Chicken", "...": "..." },
          "quantity_grams": 200,
          "macros": { "calories": 400, "protein_g": 20, "carbs_g": 40, "fat_g": 10 },
          "alternatives": [
            {
              "id": 56,
              "food": { "id": 45, "...": "..." },
              "quantity_grams": 150,
              "macros": { "...": "..." },
              "alternatives": []
            }
          ]
        }
      ]
    }
  ],
  "summary_by_day": { "0": { "calories": 400, "protein_g": 20, "carbs_g": 40, "fat_g": 10 } },
  "created_at": "2026-09-09T10:00:00+00:00",
  "updated_at": "2026-09-09T10:00:00+00:00"
}
```

FR-14: `macros` on an item is that item's own calories/macros at its quantity.
`macros` on a meal, and every value under `summary_by_day`, sums **planned
items only** — an alternative is a substitute, never added on top of the
plan's total (it's still fully reported on its own `macros` key, so the UI can
show "if they had this instead"). `summary_by_day` is keyed by `day_index`
(as a string, since it's a JSON object key) — a plan with no day-specific
meals reports everything under key `"0"`.

### `GET /clients/{id}/meal-plans/{planId}`

**200 OK** — same shape as above. **404** if `planId` doesn't belong to `id`.

### `PUT /clients/{id}/meal-plans/{planId}`

Same request/response shape as `POST`. This is also how an AI draft
(`is_ai_draft: true`) gets edited before it's approved — there's no separate
"edit a draft" endpoint (S3-07).

Send the plan as a whole form; the server **reconciles** it against what is
stored rather than rebuilding it. Identity is (meal slot, food): the same
food in the same `name`/`day_index` meal is the same item, so adjusting a
portion keeps that item's `id`. Changing the food, or dropping a meal/item,
really does delete the old row.

That matters beyond ids: `meal_logs.meal_item_id` points at these rows, and
adherence is counted live over that column. Before reconciling, every edit
nulled the reference on all historical logs, so adjusting one portion
silently rewrote the client's **past** adherence downward and could flip
them to `declining` on the strength of the nutritionist's own edit. A
client's logged history now only becomes unattributed when the item it was
measured against is genuinely gone.

### `POST /clients/{id}/meal-plans/{planId}/activate`

No request body. **200 OK**, same shape, `status: "active"`, `is_ai_draft:
false` (activating a draft is how it gets approved — BR-6/BR-10), and
`activated_at` stamped with the moment it happened.

`activated_at` is when the client could first actually follow the plan, as
opposed to `created_at` (when it was drafted). It is what
[`daily_calories`](#get-clientsidprogressfromyyyy-mm-ddtoyyyy-mm-dd) uses to
decide which days a plan was in force, and the date a case review needs when
asking when an AI-drafted plan was approved. Null on drafts, and on plans
that predate the column.

### `POST /clients/{id}/meal-plans/ai-draft`

F-5 (PRD, P1) — "Suggest a starting plan." The body is optional; the client's
`HealthProfile` (calorie target, allergies) drives it. Optional booleans:
`prefer_economical`, `prefer_easy_prep` (soft preferences) and
**`only_kitchen`** («من مطبخي فقط»): draft from the foods in her kitchen
(`PUT /foods/{id}/kitchen`) only. Allergen and meal-slot rules still apply to
them. A slot (breakfast, snack, lunch, dinner) with fewer than **three** of her
foods that suit it is topped up from the catalogue, for that slot only, and the
response says so: `warnings` gains `kitchen_too_few` and the body gains
`"kitchen": { "short_slots": ["breakfast"], "catalogue_items": [{ "meal": "breakfast", "food_id": 12, "role": "planned" }] }`
(`role` is `planned` or `alternative`). With the option off, nothing changes.

Two generation paths, both producing the identical response shape (see
`AiDraftPlanService`'s docblock):

1. **LLM** — an OpenAI-compatible chat completion (`config/ai.php`; Groq's free
   tier by default), attempted only when `OPENAI_BASE_URL` **and**
   `OPENAI_API_KEY` are both set in the serving environment. The model may only
   choose from the allergy-filtered approved foods it is handed, and every
   response is re-validated against that exact list before it is trusted — an
   invented `food_id`, an out-of-range quantity, or the same headline food
   repeated across meals discards the **whole** response, not just the bad part.
2. **Rule-based** — the original generator, used whenever no provider is
   configured, the call fails (network, HTTP error including a `429` rate
   limit, unparseable JSON), or the response fails that validation. Picks the
   best calorie-matching **approved** food per slot plus up to two alternatives.

Both split the client's daily calorie target across the four meal slots by a
standard clinical rule of thumb (breakfast 25% / snack 10% / lunch 35% /
dinner 30%) and exclude any food whose name contains one of the client's
allergy terms (case-insensitive substring match — a real safety net,
explicitly not a certified allergen system: it can't catch an allergen an
ingredient name doesn't mention).

The fallback is silent by design: a caller always gets a usable draft and
never an AI error. The plan records which path ran in **`is_ai_fallback`**:
`false` when the model's choice was used, `true` when the rule-based calorie fit
was (no provider configured, the call failed, or the response failed
validation). The dashboard labels only `false` drafts «مسودة ذكية». The field
is in the nutritionist's plan responses only, never in the patient's
`GET /me/meal-plan`. Plans created before the field existed read `false`.

When the LLM path runs, the patient's allergies are sent to the model as
`must_avoid_allergies`, with a hard rule to never choose a food that contains
or derives from one (e.g. milk → cheese, labneh, yogurt; gluten → bread,
manakish; sesame → tahini, hummus, halawa). The name-based pre-filter still
removes matching foods before the model sees the list, and any food id the
model invents still discards the whole response.

The model is shown at most 80 foods (curated Arabic dishes first, then foods
the admin or nutritionists added, then Arabic-named catalog foods), as compact
rows: the full catalog would exceed the provider's request size limit (HTTP
413). A short rate limit (Retry-After up to 10 s) or a provider-side JSON
validation error is retried once before the draft falls back.

**201 Created** — same shape, `is_ai_draft: true`, `status: "draft"`. Always a
draft; the nutritionist reviews (`PUT`, if anything needs changing) and
approves (`activate`) it exactly like any hand-built plan.

**422** — the client has no `HealthProfile` yet (nothing to target), or every
approved food conflicts with a listed allergy.

---

## Meal Plan Templates (Sprint 3)

S3-03 / FR-15. `permission:plans.manage`. A template is a plan with no
`subscriber_id` (`is_template: true`) that the nutritionist owns directly —
saving one is a snapshot (editing the original client's plan afterward never
changes the template), and applying one clones its meals/items into a brand
new `draft` for the target client, which still needs its own `activate` call.

### `GET /meal-plan-templates`

**200 OK** — this nutritionist's own templates (never another nutritionist's),
same response shape as a meal plan.

### `POST /clients/{id}/meal-plans/{planId}/save-as-template`

```json
{ "name": "High-protein weight loss (1800 kcal)" }
```

`name` is optional (nullable, max 255) — send an empty body to save
without one. Only a template is ever named; a hand-built client plan's
`name` is always null, since it has one audience and doesn't need to be
told apart from another (see the `meal_plans` migration). Worth setting
in practice: a library of several similarly-sized templates otherwise
reads as "3 meals · 876 kcal" repeated with nothing to tell them apart.

**201 Created** — a new template cloned from `planId`.

### `POST /meal-plan-templates/{templateId}/apply/{subscriberId}`

No request body. **201 Created** — a new `draft` plan for `subscriberId`,
cloned from the template. **404** if `templateId` isn't this nutritionist's
own template, or `subscriberId` isn't their own client.

---

## Food Submission & Approval (Sprint 3)

S3-05 / FR-24, BR-5.

### `POST /foods`

`permission:foods.suggest` (nutritionist). Enters `status: "pending"` —
invisible to [Food Search](#food-search-sprint-2) (yours included) until an
admin approves it.

**Request**:

```json
{
  "name_en": "Kabsa",
  "name_ar": "كبسة",
  "calories_per_100g": 180,
  "protein_g_per_100g": 8,
  "carbs_g_per_100g": 22,
  "fat_g_per_100g": 6,
  "fiber_g_per_100g": 1.5
}
```

At least one of `name_en` / `name_ar` is required, not both. `source` and
`status` aren't request fields — the server sets `source: "nutritionist"`,
`status: "pending"`, and attributes `submitted_by` to the caller; a submission
can't arrive pre-approved or attributed to someone else.

**201 Created** — the same shape as a [Food Search](#food-search-sprint-2)
result, plus `status`.

### `GET /foods/pending`

`permission:foods.approve` (admin). The review queue — without this, nothing
else surfaces a pending submission to act on. **200 OK**, paginated, same
shape as search results.

### `POST /foods/{id}/approve` · `POST /foods/{id}/reject`

`permission:foods.approve` (admin). No request body. **200 OK** with the
updated food (`status: "approved"` or `"rejected"`). **403** for a
nutritionist, including on their own submission — approval is an admin-only
action, not a self-service one.

---

## Client's Own Plan (Sprint 3)

S3-04 / FR-16. `permission:plans.view.own` (client role).

### `GET /me/meal-plan`

No route parameter — the caller's own `Subscriber` row is resolved from their
JWT, not supplied by them, so there is no client-supplied ID for one client to
point at another client's plan with. `permission:plans.view.own` is held by
the `client` role only (PRD §2.2's permission matrix) — a nutritionist or
admin calling this gets **403**, not a 204; the endpoint only exists for a
client viewing their own plan.

**200 OK** — this client's current **active** plan (never a `draft` or an
unapproved AI draft — BR-6/BR-10), same shape as [Meal
Plans](#meal-plans-sprint-3). **204 No Content** — no active plan yet.

---

## System (Operational)

Read-only operational checks for the **deployment's operator**: **admin role
only** (`403` for a nutritionist or a patient, `401` without a token). They
report which credentials and scheduled jobs a deployment has configured — never
the secrets, never client data. The patient app and the nutritionist dashboard
must not call them (the dashboard's admin overview already shows what it needs).
Get an admin token with `POST /auth/login` using the admin account.

### `GET /system/ai-status`

Whether **this deployed environment** has an AI provider configured for
[`ai-draft`](#post-clientsidmeal-plansai-draft). Setting an environment
variable in a hosting dashboard doesn't prove the running process received it,
and the AI draft's fallback is deliberately silent, so without this the only
way to tell an unconfigured environment from a failing one was to inspect the
arithmetic of a returned plan.

**200 OK**

```json
{
  "configured": true,
  "provider_host": "api.groq.com",
  "model": "openai/gpt-oss-120b",
  "timeout_seconds": 12,
  "summary": {
    "configured": true,
    "provider_host": "api.groq.com",
    "model": "openai/gpt-oss-120b",
    "shares_draft_key": false
  }
}
```

Never returns the API key, in whole or in part, and makes no call to the
provider (so it can't be polled to burn quota). `configured: false` means this
environment never attempts an LLM call at all. `configured: true` while drafts
still come back rule-based means the call itself or its validation is failing
— check the application log for `AI draft:`.

`summary` reports the same thing for the weekly-summary feature's own
optional credential (S5-03 follow-up — `OPENAI_SUMMARY_*`, isolated from the
draft feature's key/quota via a contextual binding so the two features don't
compete for one rate limit). `shares_draft_key: true` means `OPENAI_SUMMARY_*`
isn't set in this environment and the summary job is still spending the
draft feature's quota — set the `OPENAI_SUMMARY_*` vars and redeploy to
split them.

### `GET /system/fcm-status`

The FCM twin of `ai-status`, for the same reason: `notifications:send-log-reminders`
(S5-06) fails closed by design, so a silently misconfigured environment and a
correctly configured one with nothing due to send yet are indistinguishable
from outside the container — this is the one way to tell them apart without
SSH/console access and without sending a real push to find out.

**200 OK**

```json
{ "configured": true, "source": "credentials_json_base64" }
```

`source` is `"credentials_json_base64"`, `"credentials_json"`,
`"credentials_path"`, or `null` — base64 wins when more than one is set,
matching `FcmPushService`'s own precedence.

> ⚠️ On a git-push PaaS deploy (Taqat/Dokku), `source` should read
> `"credentials_json_base64"`. This is not a style preference: setting the
> raw JSON directly as `FIREBASE_CREDENTIALS_JSON` on this project's own
> Taqat deployment **broke login and register outright** — the JSON's
> unescaped `"` characters corrupted Taqat's own env-var storage before
> the app ever got a chance to log an exception, so nothing showed up in
> the application log either. `source: "credentials_json"` on a PaaS
> deploy is itself a signal something is set up wrong, independent of
> whether `configured` reads true.

Never returns the JSON/key content, and makes no call to Firebase.

### `GET /system/scheduler-status` — also: what the app sees of the request (B1)

The response gains a `request` block (admin only, like the whole route):
`client_ip`, `remote_addr` (the address the request reached PHP from — behind
Taqat this is the **proxy**, the value for `TRUSTED_PROXIES`), `forwarded_for`,
`forwarded_proto`, `scheme`, `trusted_proxies` and **`trusted_proxy_match`**
(`true` when `TRUSTED_PROXIES` covers `remote_addr`; `false` while it is set means
the proxy's address changed). See DEPLOYMENT.md "Trusted proxy".


When each scheduled job last ran, and what the 06:00 run did. The jobs fail
silently by design, and on Taqat each cron run happens in a one-off
container whose output is gone afterwards, so this is the way to confirm
from outside that the morning job ran. Admin only.

**200 OK**

```json
{
  "timezone": "Asia/Riyadh",
  "self_trigger": true,
  "jobs": {
    "alerts": {
      "last_ran_at": "2026-09-29T03:00:04+00:00",
      "last_slot": "2026-09-29T03:00:00+00:00",
      "overdue": false,
      "last_result": {
        "ran_at": "2026-09-29T03:00:04+00:00",
        "patients": 12, "status_changes": 3, "failures": 0,
        "stable": 8, "declining": 1, "stopped_logging": 3
      }
    },
    "reminders": { "last_ran_at": "...", "last_slot": "...", "overdue": false },
    "summaries": { "last_ran_at": "...", "last_slot": "...", "overdue": false }
  }
}
```

Times are UTC; 06:00 Riyadh is 03:00 UTC. `last_result` is `null` until the
06:00 job has run once. `stable` / `declining` / `stopped_logging` count the
active clients after that run's adherence refresh.

---

## Patient Consent (BR-17)

Before the patient app can read or write anything about the patient, the
patient must accept the **current version** of the privacy policy. The version
and the URL of the policy come from the server's configuration
(`CONSENT_VERSION`, `CONSENT_POLICY_URL`); the policy text itself is not part of
the API. **The gate is always on**: without `CONSENT_VERSION` the server uses a
default version (`2026-10-01`), and without `CONSENT_POLICY_URL` the URL is the
dashboard's `/privacy` page on `FRONTEND_URL`, or `null` if that isn't set
either. A missing setting never switches the gate off and never blocks the app;
the admin overview warns about it instead.

Role `client` only (a nutritionist token gets `403`), no id in the URL;
`follow_up_ended` (`403`) for an archived patient.

### `GET /me/consent`

```json
{
  "required": true,
  "current_version": "2026-10-01",
  "accepted_version": null,
  "accepted_at": null,
  "policy_url": "https://dashboard.example/privacy"
}
```

| field | meaning |
|---|---|
| `required` | `true` while the patient has not accepted `current_version` — show the consent screen |
| `current_version` | the version in force (always set) |
| `accepted_version`, `accepted_at` | the patient's most recent acceptance, of **any** version (`null` if none). Differs from `current_version` after the policy changes |
| `policy_url` | where the patient reads the policy; `null` if the server has no URL for it (show the consent screen without a link) |

### `POST /me/consent`

Records that the patient accepts the current version, with the time, IP address
and user agent the request came from. Body is optional:

```json
{ "version": "2026-10-01" }
```

Send `version` (the value the app showed) so a patient can never accept a
policy version other than the one on their screen: if it is not the current
version the answer is `409 consent_version_mismatch` (with `current_version`) —
fetch `GET /me/consent` again and re-show.

Idempotent per version: **201** the first time this version is accepted, **200**
if it already was (the first record stands). Both return the same body as
`GET /me/consent` (now `required: false`). When the policy version changes,
`required` becomes `true` again for everyone, the old acceptance is kept as
history, and accepting adds a new record.

### The gate: `403 consent_required`

Every patient data endpoint refuses until consent is accepted:

```json
{
  "message": "You must accept the privacy policy to continue.",
  "code": "consent_required",
  "current_version": "2026-10-01",
  "policy_url": "https://dashboard.example/privacy"
}
```

Gated: every patient data route — `GET /me/meal-plan`, `/me/meal-logs*`,
`/me/measurements*`, `GET /me/adherence`, `GET /me/progress`, `/me/reviews`,
`/me/tasks/*`, `/me/notifications*`, `/me/notification-preferences`,
`/me/health-profile`, `/me/proposals*`, `/me/appointments*` and
`GET /foods/search` (for a patient).
**Not gated**: `POST /auth/login|refresh|logout`, invite activation,
`GET /auth/me`, **`PUT /me/password`**, `GET|POST /me/consent`,
`GET /me/nutritionist`, `PUT /me/fcm-token`, `DELETE /me/account`. Precedence when several apply:
`401` → `403 follow_up_ended` → `403 consent_required`.

### Configuration warnings (admin)

`GET /admin/overview` carries the values in force and whether each was set in
the environment:

```json
"consent": {
  "version": "2026-10-01",
  "version_set": false,
  "policy_url": "https://dashboard.example/privacy",
  "policy_url_set": false
}
```

The admin panel shows a warning while `version_set` or `policy_url_set` is
`false`. Nothing is refused because of it.

### Nutritionists and their last activity (admin)

`GET /admin/nutritionists?q&activity&page` lists every nutritionist account.
Each row says when that person last used the dashboard, and nothing about their
patients beyond the two counts it already had:

```json
{ "last_active_at": "2026-12-28T07:40:00+00:00", "activity": "active" }
```

`last_active_at` is the time of their newest session token (signing in makes
one, and so does about every 15 minutes of use); no address or device is sent.
`activity` is `active` (within 7 days), `away` (8 to 30 days ago), `stopped`
(longer ago) or `none` (no session on record, `last_active_at: null`).
`?activity=` narrows the list to one of them; another value is ignored.

Each row also says whether they build recipes of their own (2026-12-30,
additive):

```json
{ "recipes_count": 4, "last_recipe_at": "2026-12-27T15:10:00+00:00" }
```

`recipes_count` is what their own list holds (`GET /recipes`): an archived
recipe is not counted, and a dish edited while a plan uses it counts once.
`last_recipe_at` is when they last added a recipe, archived since or not;
editing one does not move it, and it is `null` when they never added any. What
the recipes are (name, ingredients, photo) is not sent.

`meta.activity` counts the four (demo accounts left out, like `total`) for
everyone `q` finds, whichever one is listed, and `meta.activity_days` carries
the limits: `{ "active": 7, "away": 30 }`.

### Which patients still use the app (admin, 2026-12-28)

`GET /admin/clients?q&activity&page` (permission `users.manage`) lists the
patients in follow-up by file number. It never says who a patient is: the
privacy policy tells them that their data is shared with their nutritionist
only, so there is no name, contact or health data here, and `q` does not look
in them (an answer to a name would tell that this person is a patient).

```json
{
  "data": [
    {
      "id": 674,
      "code": "PT-101",
      "nutritionist": { "id": 5, "name": "د. ليلى حداد" },
      "last_active_at": "2026-12-28T07:40:00+00:00",
      "activity": "active",
      "created_at": "2026-10-02T09:12:00+00:00"
    }
  ],
  "meta": {
    "current_page": 1, "last_page": 1, "total": 1, "per_page": 20,
    "activity": { "active": 1, "away": 0, "stopped": 0, "none": 0 },
    "activity_days": { "active": 7, "away": 30 }
  }
}
```

- `last_active_at` and `activity` are the ones the patient's own nutritionist
  gets from `GET /clients`: the newest session, or a meal logged since.
- `code` is unique for one nutritionist, not on the platform: read it with
  `nutritionist`.
- `q` finds a file number or a nutritionist's name. `activity` and the two
  `meta` fields work as in `GET /admin/nutritionists`.
- Ended follow-ups and demo patients are left out of the list and the counts.

## Account deletion (BR-18)

### `DELETE /me/account`

The patient deletes their own account from the app (in-app path:
**ملفي ← حذف الحساب**). Role `client` only, no id in the URL; **not** behind the
consent gate (a patient who hasn't accepted the policy can still leave).

```json
{ "password": "the patient's current password" }
```

| status | when |
|---|---|
| 204 | deleted. Nothing is returned |
| 422 | `password` is missing, or is not the account's password (`errors.password`) |
| 429 | too many attempts: the limit is 5 per minute per patient (`ACCOUNT_DELETION_ATTEMPTS_PER_MINUTE`), counted whether or not the password was right |
| 403 | caller is a nutritionist; or `follow_up_ended` for an archived patient |
| 401 | no / invalid / already-deleted-account token |

**What is deleted** — the same deletion the nutritionist's
[`DELETE /clients/{id}`](#delete-clientsid) performs, in one transaction: the
login account and everything recorded about the patient — health profile,
measurements, meal plans (with their meals and items), meal logs, alerts, AI
summaries, invites, consent records, refresh tokens, device push token, and any
password-reset token or session. It is irreversible. Every refresh token is gone
with the account, and the access token in hand stops working at once (`401`), so
the app should clear its local data and tokens and return to the signed-out
screen. The patient's code is never issued again.

**What the nutritionist sees** — a notice on their dashboard with only the
patient's **code** and the **date**; no name, phone or any other detail
(`GET /notices` below). A deletion the nutritionist performs themselves leaves no
notice.

**Archived patients.** A patient whose follow-up has ended gets
`403 follow_up_ended` on every route, this one included, so they can't delete
from the app; the public page `/account-deletion` on the dashboard site tells them to ask
their nutritionist (who can delete them) or support.

### `GET /notices` and `DELETE /notices/{id}`

For the **nutritionist** (permission `alerts.view`): notices that a patient
deleted their own account, newest first, own notices only.

```json
[
  { "id": 4, "patient_code": "PT-104", "deleted_at": "2026-10-03T09:20:00+00:00" }
]
```

`DELETE /notices/{id}` dismisses (permanently removes) one: **204**, or **404**
for a notice that isn't yours or is already gone. A patient token gets `403`.

## Meal & Weight Logging (Sprint 4)

What the client actually ate and weighed, as opposed to what was planned
for them. All endpoints below are the **client's own** — the subscriber is
resolved from the JWT and never supplied by the caller, so there is no id
here to point at another client's records with (same shape as
`GET /me/meal-plan`).

Permission: `logs.manage.own` (client role).

**BR-16 — every log belongs to a meal.** Each log carries a `meal_type`
(`breakfast`, `lunch`, `dinner` or `snack`). For an on-plan log the server
sets it from the plan meal the `meal_item_id` sits in — anything sent is
ignored, so the client cannot log a planned dinner item as breakfast. For an
off-plan log the client's value is used (case-insensitive). When it sends none,
or one that isn't one of the four, the server infers the meal from the **local
time** of `logged_at` — the offset sent with it, or the server's timezone (UTC)
when it has none; with no `logged_at`, the current time in UTC:

| local time | meal |
|---|---|
| 05:00–10:59 | `breakfast` |
| 11:00–16:59 | `lunch` |
| 17:00–22:59 | `dinner` |
| any other time | `snack` |

The ranges are configurable (`MEAL_TIME_BREAKFAST`, `MEAL_TIME_LUNCH`,
`MEAL_TIME_DINNER`, each `HH:MM-HH:MM`). The patient can correct an off-plan
log's meal type with `PATCH` within the edit window. A `logged_at` sent with an
offset is stored as that instant (returned in UTC). Logs created before this field existed
were backfilled the same way: on-plan rows from their plan meal, off-plan
rows left `null`.

**BR-9 — what "on-plan" means.** A log carrying a `meal_item_id` is
on-plan; a log without one was eaten outside the plan. Both the planned
item and any of its permitted alternatives are rows in `meal_items`, so
choosing a listed alternative counts as on-plan, not as a deviation.

### `POST /me/meal-logs`

```json
{
  "food_id": 42,
  "meal_item_id": 17,
  "quantity_grams": 300,
  "logged_at": "2026-09-13T12:30:00+00:00",
  "idempotency_key": "9f1c2b64-8a2e-4f3a-9a1b-2c3d4e5f6a7b"
}
```

| field | required | notes |
|---|---|---|
| `food_id` | yes | must be an **approved** food |
| `meal_item_id` | no | omit when the food was outside the plan |
| `meal_type` | no | `breakfast` \| `lunch` \| `dinner` \| `snack` (case-insensitive). Ignored when `meal_item_id` is present — the server uses the plan meal's name. Off-plan without it (or with an unrecognised value): inferred from the local time of `logged_at` (BR-16). Never a `422` |
| `quantity_grams` | yes | 1–5000 |
| `logged_at` | no | defaults to now; must not be in the future. Send it **with its UTC offset** (e.g. `+03:00`). More than 7 days back: accepted and marked `is_late` (BR-19). More than 90 days back: `422` with `code: entry_too_old`. Send the real time an offline entry was made, not the sync time |
| `idempotency_key` | no | UUID; see retry semantics below |

`meal_item_id` is validated by **ownership**, not existence: it must belong
to a plan assigned to the authenticated client. Referencing another
client's meal item returns `422`, not `404` — it is a validation failure on
the field, and confirming the row exists would itself leak information.

`food_id` must match the referenced item's own food. "I ate the planned
item, but the food was something else" is rejected (`422` on `food_id`),
because letting it through would count a meal as on-plan that never
matched the plan.

**201** with the created log:

```json
{
  "id": 5,
  "food": { "id": 42, "name_en": "Chicken Kabsa", "calories_per_100g": 165 },
  "quantity_grams": 300,
  "macros": { "calories": 495, "protein_g": 30, "carbs_g": 54, "fat_g": 18 },
  "meal_item_id": 17,
  "meal_type": "lunch",
  "is_on_plan": true,
  "logged_at": "2026-09-13T12:30:00+00:00",
  "is_late": false,
  "edited_at": null,
  "editable_until": "2026-09-20T12:30:00+00:00"
}
```

`meal_type` is `null` only on an off-plan log recorded before BR-16.
`editable_until` is **when the log reached the server** (`created_at`) plus the edit window (BR-15, below), not `logged_at` plus it.
`is_on_plan` is returned so the web and mobile clients do not each
re-derive BR-9 from `meal_item_id` being null.

**Late and too old (BR-19).** A `logged_at` more than **7 days** in the past
(`LOG_LATE_AFTER_DAYS`) is still saved, and the log comes back with
`is_late: true`: an offline queue that syncs late never loses data, and the
nutritionist's dashboard marks the entry "تسجيل متأخر". It counts like any other
log in adherence, alerts and progress. Only a `logged_at` more than **90 days**
back (`LOG_REJECT_AFTER_DAYS`) is refused — at that age the device clock is
wrong:

```json
{
  "message": "The logged_at is older than entries may be dated.",
  "code": "entry_too_old",
  "max_age_days": 90,
  "errors": { "logged_at": ["The logged_at may not be more than 90 days in the past."] }
}
```

The app should drop such a queued entry and tell the patient; retrying can
never succeed. The check runs **after** the retry check below, so replaying an
entry the server already saved returns `200` regardless of its age.

**Retry semantics (S4-05).** Send an `idempotency_key` when replaying a
queued offline entry. If a log with that key already exists for this
client, the endpoint returns **200** with the *existing* log instead of
creating a second one. 200-not-error is deliberate: it lets the mobile
queue treat the retry as success and stop retrying. A genuine second
helping is a different entry — give it a different key.

### `GET /me/meal-logs?from=YYYY-MM-DD&to=YYYY-MM-DD`

Paginated (**15 items a page**), newest first. `from`/`to` are optional but must be sent
**together**; they are dates in the clinic's time zone (`SCHEDULE_TIMEZONE`), not UTC — a half-open range returns `422`, rather than silently
falling back to the full history.

### `PATCH /me/meal-logs/{id}` and `DELETE /me/meal-logs/{id}`

**BR-15 — the edit window.** A patient can correct or remove their own log
for **7 days after it reached the server** (`created_at`; config
`LOG_EDIT_WINDOW_DAYS`; every log response carries `editable_until`). An entry
queued offline and synced late therefore still gets its full week; a late entry
is **not** locked on arrival. After that the log is locked. `logged_at` may be
moved by at most 7 days from where it is now (`422 logged_at_move_too_far`) and
never beyond 90 days back (`422 entry_too_old`). A `PATCH`
that changes something sets `edited_at` to the time of the edit (a `PATCH` that
sends the values already stored changes nothing and leaves it as it was); the
nutritionist's dashboard marks such an entry "معدّلة". `{id}`
is looked up among the caller's own logs only: another patient's log — or one
that doesn't exist, or was already deleted — is `404`. Checks run in a fixed
order: `404`, then `403 log_locked`, then body validation (`422`).

`PATCH` body — send at least one:

| field | notes |
|---|---|
| `quantity_grams` | 1–5000 |
| `logged_at` | not in the future, and not older than the edit window (an older date would lock the entry at once, `422`) |
| `meal_type` | `breakfast` \| `lunch` \| `dinner` \| `snack`. **Off-plan logs only** — an on-plan log's meal comes from the plan (BR-16), so sending it for one is `422` on `meal_type` |

`food_id`, `meal_item_id` and `idempotency_key` are **not editable** and are
refused with `422` if sent (the food can't change: delete the log and log the
right one). `200` returns the log in the same shape as `POST` (with macros
recomputed for the new quantity).

`DELETE` returns `204` with no body.

Both recompute the patient's `last_logged_at`, adherence status and alerts, so
the dashboard reflects the change straight away.

| status | when |
|---|---|
| 200 / 204 | done |
| 403 `log_locked` | past the edit window (`editable_days` in the body) |
| 403 | caller is not a patient (a nutritionist), or `follow_up_ended` for an archived patient |
| 404 | not this patient's log, or no such log |
| 422 | invalid or prohibited field, nothing to change, or a `logged_at` in the future / outside the edit window (plain validation error on `logged_at`) |

### `POST /me/measurements`

> Renamed from `POST /me/weight-logs` in **S4-16**. It stopped being
> weight-only once the four circumference fields were added. No consumer
> had been built, so the rename was free then and would have cost a client
> migration after S4-11/S4-17.

```json
{
  "weight_kg": 82.5,
  "waist_cm": 92.5,
  "hip_cm": 101,
  "thigh_cm": 58,
  "arm_cm": 31.5,
  "recorded_at": "2026-09-14"
}
```

Writes to `body_composition_readings` (SRS §2.4), the same table the
nutritionist writes to, so the progress chart reads one series.

**BR-11 — what a client may send.** The split is by *instrument*, not by
trust: a scale and a tape measure are all a remote client needs, so
`weight_kg`, `waist_cm`, `hip_cm`, `thigh_cm`, `arm_cm` are accepted.
`body_fat_percent`, `muscle_mass_kg` and `water_percent` come off a
bio-impedance analyser and are **silently dropped** if sent here — they are
entered only through the nutritionist's own endpoint.

**`weight_kg` is required** (1–500): every reading is stored with a weight, which is
also the series the weight-trend chart plots. The tape figures (`waist_cm`,
`hip_cm`, `thigh_cm`, `arm_cm`) are optional extras on top of it. A body without
`weight_kg` — including a tape-only entry — returns `422` on `weight_kg`. (It
used to pass validation and answer `500`.)

**BR-13 — `source`.** A client's entry is stamped `self-reported`; the
nutritionist's endpoint stamps `clinic-analyser`. Every reading carries the
flag so the two are never silently mixed in one clinical series, and so
charts (S4-18) can mark which figures are analyser-grade.

Idempotent by date: one reading per day, so re-sending the same day updates
that row. **201** on first write for a date, **200** when it updated an
existing one. No `idempotency_key` — the date is the key.

> A client editing a day the nutritionist already measured in clinic does
> **not** downgrade that row to `self-reported`. The analyser figures on it
> remain analyser figures, so `source` is left as-is on update.

### `GET /me/measurements` and `DELETE /me/measurements/{id}`

The patient's own measurement history, for the app's history screen.

`GET /me/measurements?from=YYYY-MM-DD&to=YYYY-MM-DD` — **200**, a plain array
(not paginated), **oldest first**, of every reading — clinic and
self-reported — each with every field plus `source` (BR-13) and `is_late` (BR-19). `from`/`to` are
optional and must be sent together (a half-open range is `422`).

```json
[
  { "id": 3, "recorded_at": "2026-08-01", "source": "clinic-analyser", "is_late": false, "edited_at": null, "weight_kg": 82, "body_fat_percent": 24.5,
    "muscle_mass_kg": 33, "water_percent": 51, "waist_cm": 90, "hip_cm": null, "thigh_cm": null, "arm_cm": null,
    "deletable_until": null },
  { "id": 9, "recorded_at": "2026-09-14", "source": "self-reported", "is_late": false, "edited_at": null, "weight_kg": 79.5, "body_fat_percent": null,
    "muscle_mass_kg": null, "water_percent": null, "waist_cm": null, "hip_cm": 100, "thigh_cm": null, "arm_cm": null,
    "deletable_until": "2026-09-21T00:00:00+00:00" }
]
```

`deletable_until` (BR-15) is the end of the edit/delete window — **arrival
(`created_at`) plus 7 days**, whatever date the reading is for — and `null` on a
clinic reading. `edited_at` is when the patient
last changed the reading's figures (`null` if never).

`DELETE /me/measurements/{id}` — **204**. Only the patient's **own
self-reported** readings, only inside that window. The id is looked up among
the caller's readings, so another patient's id is `404`.

| status | when |
|---|---|
| 204 | deleted |
| 403 `reading_not_deletable` | a clinic reading — only the nutritionist can remove it |
| 403 `log_locked` | past the edit window |
| 403 | caller is a nutritionist, or `follow_up_ended` for an archived patient |
| 404 | not this patient's reading, or already deleted |

**BR-19 / BR-15 on `POST /me/measurements`.** A *new* reading dated more than 7
days back is saved and marked `is_late: true`; only one dated more than 90 days
back is `422` with `code: entry_too_old` and `max_age_days` (same shape as on
meal logs). The day counts: a reading dated exactly 7 days ago is on time, 8
days ago is late. Re-sending a day that already has a reading is an update; once
that day's edit window has closed it is refused with `403 log_locked` — unless
the figures sent are the ones already stored, which is treated as a replay and
answered `200`.

### `GET /me/meal-logs` and nutritionist readings

`GET /clients/{id}/body-composition-readings` and
`POST /clients/{id}/body-composition-readings` are unchanged except that
they now also accept `hip_cm`, `thigh_cm`, `arm_cm`, and every response
carries `source`, `is_late` (BR-19: a self-reported reading the patient
entered more than 7 days after its date; always `false` on a clinic reading)
and `edited_at` (BR-15: when the patient last changed the reading's figures, or
`null`). The same two are on every `weight_trend` point and on the `latest` /
`previous` snapshots of `GET /clients/{id}/progress` and `GET /me/progress`, so
the dashboard can mark those readings "تسجيل متأخر" and "معدّلة".

---

## Adherence & Progress (Sprint 4)

Permission: `progress.view`. The `clients/{id}/…` routes below are the
**nutritionist's**: the bound subscriber is re-checked with `belongsToCaller()`,
so reading another nutritionist's client returns **404**, not 403 — the id is
not confirmed (and a client token is always `404` there). The patient's own
view is [`/me/adherence` and `/me/progress`](#get-meadherence-and-get-meprogress).

### `GET /clients/{id}/adherence?from=YYYY-MM-DD&to=YYYY-MM-DD`

```json
{
  "from": "2026-09-08",
  "to": "2026-09-14",
  "total_logs": 25,
  "on_plan_logs": 18,
  "off_plan_logs": 7,
  "logged_days": 6,
  "window_days": 7,
  "required_days": 4,
  "sufficient_data": true,
  "adherence_percent": 72,
  "previous": { "from": "2026-09-01", "to": "2026-09-07", "adherence_percent": 85 },
  "change_pp": -13,
  "status": "declining",
  "reference_percent": 70
}
```

Per FR-18 the denominator is what the client **logged**, not what they were
planned to eat. Measuring against planned items would merge two different
failures — eating the wrong thing, and not logging at all — into one number.

`adherence_percent` is **`null`, not `0`**, when nothing was logged in the
window: "0% adherent" and "no data yet" are different clinical statements.

It is also `null` when **too few days** were logged (`sufficient_data: false`):
the rate is over what was logged, so one breakfast in a week would read as 100%.
`logged_days` of `window_days` is how many days have at least one log;
`required_days` is how many a rate needs (at least 4 days and half of the
window: 4 of 7). `window_days` starts no earlier than the day the patient was
added. The same rule applies to `previous`, and `change_pp` is `null` unless
both periods have enough data. Say "not enough data" with the day count, never
a percentage.

`previous` is the equally long window immediately before this one, so the
two rates are comparable — a 7-day period against the 7 days before it.

The window defaults to the last 7 days. `from`/`to` must be sent together.

### `GET /me/adherence` and `GET /me/progress`

The patient's own view of the two endpoints above. **Identical response
bodies** — same shape, same window rules (`from`/`to` together, default last 7
days), same BR-14 `status` — for the patient the token belongs to; the
subscriber is resolved from the token, so there is no id in the URL.

Role: `client` only (a nutritionist token gets `403`); `follow_up_ended` (`403`)
for an archived patient. Nothing in the payload is derived from another
patient's data.

> **Why this exists.** `progress.view` was granted to the client role, but the
> only routes were `clients/{subscriber}/adherence|progress`, whose
> `belongsToCaller()` check compares the subscriber's nutritionist with the
> caller and so is never true for a client token: a patient always got `404`.

### Status is direction, not level (BR-14, FR-18)

> ⚠️ **Do not classify on `adherence_percent`.** Both interviewed
> nutritionists rejected a level as the trigger: Kholod named "a repeated
> lapse or a decline" as what actually prompts intervention, and Rama
> cautioned that a percentage alone guarantees no outcome because the plan
> works as a whole.

`status` is one of:

| value | meaning |
|---|---|
| `stable` | steady or improving — no alert, **even below 70%** |
| `declining` | fell by at least the material-decline threshold since the previous period — surfaced **even while above 70%** |
| `stopped_logging` | no log for `ADHERENCE_LATE_AFTER_DAYS` days (default 3, from FR-20's alert rule), or no logs in the window at all |
| `insufficient_data` | the patient is logging, but on fewer than `required_days` days, so neither a rate nor a direction can be claimed. Only in this response: the stored `adherence_status` on client objects is `null` for it |

Staleness is evaluated **before** the rate: a client who logged one perfect
meal a fortnight ago scores 100% over any window containing it, and calling
that stable would hide exactly the client the nutritionist most needs.

A client with no preceding period reads as `stable`. Absence of a prior
rate is not evidence of a fall.

`reference_percent` (70 by default) ships with the payload for **display
only** — FR-30 is explicit that it is context, not a verdict. Show it beside
the rate; never branch on it.

Labels shown to a nutritionist must describe observed behaviour and must
not imply a clinical prediction (BR-14) — see S4-19.

**Config** (`config/adherence.php`, all env-overridable):

| key | default | source |
|---|---|---|
| `reference_percent` | 70 | FR-30 — confirmed by Kholod as a practical reference |
| `material_decline_pp` | 10 | ⚠️ **placeholder, no clinical source** — see below |
| `late_after_days` | 3 | FR-20's existing "no log for 3 days" alert rule |
| `default_window_days` | 7 | dashboard comparison + weekly summary cadence |
| `sufficient_data.min_days` / `.min_share` | 4 / 0.5 | ⚠️ **placeholder**: "most of the week", to be confirmed with the nutritionists |

> ⚠️ `material_decline_pp` defines how far a rate must fall to count as
> "materially" declining. BR-14 says only "fallen materially" and neither
> nutritionist was asked to quantify it. 10pp is engineering's default and
> carries no clinical authority — it should be put to Kholod and Rama the
> same way the 70% was.

### `GET /clients/{id}/progress?from=YYYY-MM-DD&to=YYYY-MM-DD`

Everything the Client Profile & Progress screen needs in one response —
three round-trips to paint one screen is what NFR-01 is trying to avoid.

```json
{
  "weight_trend": [
    { "recorded_at": "2026-09-10", "weight_kg": 84, "source": "clinic-analyser", "is_late": false, "edited_at": null },
    { "recorded_at": "2026-09-12", "weight_kg": 82, "source": "self-reported", "is_late": false, "edited_at": null }
  ],
  "body_composition": {
    "latest":   { "recorded_at": "2026-09-12", "source": "self-reported",  "is_late": false, "weight_kg": 82, "waist_cm": 92.5, "hip_cm": 101, "thigh_cm": 58, "arm_cm": 31.5, "body_fat_percent": null },
    "previous": { "recorded_at": "2026-09-10", "source": "clinic-analyser", "is_late": false, "weight_kg": 84, "body_fat_percent": 24 },
    "change":   { "weight_kg": -2 }
  },
  "adherence": { "...": "same shape as the adherence endpoint" },
  "daily_calories": [
    { "date": "2026-09-10", "planned_calories": 1850, "logged_calories": 1720 },
    { "date": "2026-09-11", "planned_calories": 1850, "logged_calories": 0 },
    { "date": "2026-09-12", "planned_calories": null, "logged_calories": 640 }
  ],
  "weight_start": { "recorded_at": "2026-06-01", "weight_kg": 91.4 }
}
```

`weight_trend` is ordered oldest → newest, ready to plot.

`daily_calories` (S4-07) is the plan-vs-actual chart's series: one row per
day in the window, oldest → newest, no gaps. It ships here rather than
behind its own endpoint because a nutritionist has no other way to reach
their client's logs — `/me/meal-logs` is the client's own endpoint.

- `planned_calories` is **`null`, never `0`**, when there is nothing to
  compare against: the client has no active plan, the day falls **before
  that plan took effect**, or a weekly plan has no meals on that weekday.
  `0` would claim the plan prescribed no food that day, which is a
  different statement — render the two differently.
- "Took effect" is `start_date` when the nutritionist set one, otherwise
  `activated_at` (when they handed the plan to the client), otherwise
  `created_at` for plans predating that column. A plan activated today
  therefore reports `null` for earlier days in the window rather than
  grading the client against a plan that did not exist yet.
- `logged_calories` counts **everything eaten**, on-plan or not (BR-9).
  It is calories, not adherence; the on-plan ratio is `adherence` above.
- Both sides are computed by the same `macrosFor()` arithmetic that built
  the plan, so the two bars can never disagree by a rounding difference.

`weight_start` (added 2026-12) is the **first reading ever**, ignoring
`from`/`to`: the earliest `recorded_at`, and the first entered when two
share that day. It is `null` until a reading exists. The patient app uses it
for "your weight went down/up {x} kg since your first measurement"; it is
the only all-time figure in this response. Additive: clients that don't
read it are unaffected.

`change` compares the **first and last reading in the window**, answering
"what changed this month" rather than against an all-time baseline. It is
`null` when the window holds fewer than two readings — one reading is a
position, not a trend, and reporting `0` would imply the client held steady
when nothing was actually measured.

`change` also omits any metric not present at **both** ends: a client
analysed once at the clinic and self-weighing since has weight at both ends
but body fat at only one, and subtracting from null would report a
fabricated loss.

### Client status fields

`POST /me/meal-logs` updates two fields on the subscriber that the
dashboard and client list have read since Sprint 2 with nothing writing
them (SRS §2.4.2):

- `last_logged_at` — stamped on every meal log.
- `adherence_status` — recomputed as `stable`, `declining` or
  `stopped_logging` on every meal log, **and** for every active client
  (activated, not archived) once a day by the 06:00 run of
  `alerts:evaluate`, just before that run evaluates the alerts. Without the
  daily run a client who stopped logging kept the status of their last log,
  so the list read "stable" while the no-log alert fired. See "Status is
  direction, not level" above for the rule; the short version is that it
  compares this period's rate against the preceding one rather than against
  a threshold.

Stored versus live: the client list badge, its `adherence` filter and the
`GET /dashboard/overview` counts read this stored column (as of the last
meal log or 06:00 run). `GET /clients/{id}/adherence`, the `adherence` block
of `/progress` and the weekly AI summary compute the status live from the
logs at the time of the request, so during the day they can already show a
change the stored column picks up the next morning.


---

## Nutritionist Profile (Sprint 4 · S4-00)

The nutritionist's own professional details. Resolved from the JWT with no
route-bound id, so there is nothing here to point at another
nutritionist's profile with.

Gate: `role:nutritionist`. Deliberately a **role**, not a permission — the
PRD permission matrix has no "edit my own profile" entry, and inventing
one would put a permission in the seeder that no document describes.

### `GET /me/nutritionist-profile`

```json
{
  "id": 1,
  "specialty": "Clinical nutrition",
  "clinic_name": "Gaza Nutrition Center",
  "gender": "female",
  "whatsapp_number": "+970599123456",
  "reply_hours": "الأحد–الخميس 9–5",
  "bio": "Ten years of practice.",
  "plan_tier": "basic",
  "timezone": "Asia/Gaza",
  "updated_at": "2026-09-13T11:40:00+00:00"
}
```

`timezone` (X-01) is the clinic zone, an IANA name or `null` (then the server's
`SCHEDULE_TIMEZONE`). It is stored on the user, not the profile row.

The row is created on first access rather than at registration, so an
account that never opens the profile screen carries no empty row, and every
nutritionist who registered before this table existed gets one without a
backfill migration. The endpoint still answers **200**, not 201 — creating
the row is an implementation detail of reading it.

### `PUT /me/nutritionist-profile`

Accepts `specialty`, `clinic_name`, `gender`, `whatsapp_number`, `reply_hours`, `bio`, `timezone` only.

| field | rules |
|---|---|
| `timezone` | optional IANA zone (`Asia/Kuwait`). An older name that browsers still send (`Europe/Kiev`) is saved, and answered, as the name of today (`Europe/Kyiv`); `null` clears it; anything else (`GMT+3`) is `422`. Omitted: left as it is |
| `reply_hours` | optional free text, max 100 characters (e.g. «الأحد–الخميس 9–5»), not parsed; `null` clears it. Shown to patients |
| `gender` | optional, `male` \| `female`; `null` clears it |
| `whatsapp_number` | optional, **E.164**: a leading `+`, then 8–15 digits, the first not `0`, no spaces or dashes (`^\+[1-9]\d{7,14}$`); `null` clears it. Anything else is `422` |

Both are shown to the nutritionist's own patients in the app
([`GET /me/nutritionist`](#get-menutritionist)). They are `null` until the
nutritionist sets them (nothing is guessed or backfilled), and the dashboard
shows a banner asking for them while either is missing. An omitted field is
left as it is.

> ⚠️ **`plan_tier` is read-only.** It is billing state, not profile
> content. It is returned so the dashboard can display the current tier,
> but sending it is ignored — otherwise a nutritionist could move
> themselves onto a paid tier for free by adding one field to the request
> body. It will be written by the billing flow (Post-MVP).

`plan_tier` is stored as a plain string, not a database enum: the tier
names live in PRD §8 "Open Decisions" and the PRD itself says they are
worth re-examining. Allowed values are enforced at
`NutritionistProfile::TIERS`, where changing them costs no migration.

### `GET /clients/{id}/timezone` · `PUT /clients/{id}/timezone`

X-01: the zone this patient's days are cut in ("today", day views, adherence).
Nutritionist only; another nutritionist's patient is `404`; `PUT` is refused
with `follow_up_ended` for an archived patient.

```json
{ "timezone": null, "phone_timezone": "Asia/Aden", "clinic_timezone": "Asia/Gaza", "effective_timezone": "Asia/Aden" }
```

`effective_timezone` is the first set of: `timezone` (the nutritionist's
override for this patient), `phone_timezone` (sent by the app with the
notification preferences), `clinic_timezone`, then `SCHEDULE_TIMEZONE`.
`PUT` takes `{ "timezone": "Asia/Kuwait" }` or `{ "timezone": null }` to clear
the override (the field is required; an unknown zone is `422`, an older name is not).

### `DELETE /me/nutritionist-account`

FE-14. Role `nutritionist`, rate-limited (`account-deletion`). Deletes the
caller's own account and everything that is hers (profile, sessions,
appointments, templates, notices). Body: `{ "password": "..." }`; an account
created by Google sign-in may send `{ "confirm_email": "her@email" }` instead
(case-insensitive).

- **204**: deleted; every token stops working.
- **422** on `password`: neither confirmation matched.
- **409** `{ "code": "nutritionist_has_patients", "patients": 3 }`: she still
  has patients (active or archived). Nothing is deleted; she deletes them first.
- **409** `{ "code": "admin_account" }`: admins are not deleted this way.

### `GET /me/nutritionist`

For the **patient app**: the patient's own nutritionist — how to address them
and how to reach them. Role `client` only (a nutritionist token gets `403`;
`follow_up_ended` `403` for an archived patient). Resolved from the token, so
a patient can only ever see their own nutritionist. Not affected by the consent
gate.

```json
{
  "name": "Dr. Amal",
  "gender": "female",
  "clinic_name": "Gaza Nutrition Center",
  "specialty": "Clinical nutrition",
  "whatsapp_number": "+970599123456",
  "bio": "Ten years of practice.",
  "reply_hours": "الأحد–الخميس 9–5"
}
```

Exactly these seven keys and nothing else (no e-mail, phone, id or plan tier).
Every key but `name` is `null` until the nutritionist fills it in — the app must cope with each being missing (e.g.
hide the WhatsApp button). Reading it never creates a profile row.

---

## Alerts (Sprint 5 · S5-01/S5-02)

Rule-based proactive alerts (FR-20), evaluated once daily by the scheduled
`alerts:evaluate` command (06:00). Taqat needs a cron entry running
`php artisan schedule:run` every minute — Laravel's scheduler does nothing
without one.

### Three rules

| type | condition | resolves when |
|---|---|---|
| `no_log` | no meal log in `ADHERENCE_LATE_AFTER_DAYS` days (default 3, shared with adherence — FR-20), **counted from when logging is expected** (see below) | a new log lands, or there is no active plan |
| `calories_exceeded` | daily intake over `daily_calorie_needs` for 3 **consecutive, fully-logged** calendar days ending yesterday | a day falls back under target |
| `milestone` | weight moved ≥ 2kg in the goal's direction over the last 14 days | never — one-shot, debounced |

`no_log` and `calories_exceeded` describe an ongoing condition: one alert
opens, stays open (no daily spam) while the condition holds, and is marked
`resolved_at` the moment it stops. `milestone` is a one-time event with
nothing to resolve — see `is_resolved` below.

> ⚠️ **`milestone` is a placeholder.** Neither FR-20 nor the PRD defines
> what counts as a milestone, and the schema has no target-weight field.
> Fires only for `weight_loss`/`weight_gain` goals, comparing the earliest
> and latest body-composition reading in the window — **not** for
> `weight_maintenance` or `health_monitoring`, which have no stored target
> or band to measure against. `ALERTS_MILESTONE_WEIGHT_CHANGE_KG` (2.0) has
> no clinical source; `ALERTS_MILESTONE_WINDOW_DAYS` (14) reuses the
> bi-weekly measurement cadence one nutritionist described in interviews.

> ⚠️ **`calories_exceeded` excludes today.** The streak is measured over
> full calendar days ending yesterday — today's still-accumulating total is
> never counted, so the alert can't fire (or fail to fire) based on what
> time of day the job happens to run. A day with no logs at all breaks the
> streak; nothing was actually measured that day.

> ⚠️ **When `no_log` starts counting (B13).** The clock starts at the **later**
> of the patient's first sign-in (`activated_at`, else `created_at` for
> patients who were already active) and the day their **current active plan
> took effect** (`start_date`, else `activated_at`, else `created_at` — the same
> date adherence uses). A patient with **no active plan**, or a plan whose
> `start_date` is still in the future, gets **no** `no_log` alert (an open one
> resolves) and **no 20:00 reminder**. Accepted side effect: activating a new
> plan restarts the clock, so a lapsed patient's alert goes quiet for up to
> `ADHERENCE_LATE_AFTER_DAYS` (3) days — the nutritionist is already in touch.
> **BR-14 is unchanged:** the «توقف عن التسجيل» badge and the home counter still
> treat a patient who has never logged as stopped, so a brand-new patient shows
> the badge without an alert.

### `GET /alerts?is_read=&subscriber_id=`

Nutritionist-only (`alerts.view`). Isolation is via `whereHas('subscriber')`
— `Alert` has no `nutritionist_id` of its own, so it inherits `Subscriber`'s
own scope through the relation.

```json
{
  "id": 12,
  "subscriber_id": 4,
  "subscriber_name": "Sara Ahmad",
  "subscriber_code": "PT-101",
  "subscriber_phone": "+970599000111",
  "type": "calories_exceeded",
  "message": "Daily calorie target exceeded for 3 consecutive days.",
  "is_read": false,
  "is_resolved": false,
  "quick_request_id": null,
  "created_at": "2026-09-15T06:00:00+00:00"
}
```

`subscriber_phone` is the patient's number as stored, or `null` when there is none: it lets the dashboard offer a one-tap WhatsApp follow-up. It is only ever sent to the patient's own nutritionist.

`quick_request_id` is the request a `quick_request` alert is about (so the
dashboard can open it directly); `null` for every other type.

Both filters are optional and independent; omitting `is_read` returns both
read and unread — it is never defaulted to unread-only.

`subscriber_name`/`subscriber_code` exist because this list is roster-wide —
without them a caller has only an id per row, and cannot say whose alert it
is without a second lookup per row. `is_resolved` is `false`, never `null`,
for a `milestone` alert too — it has no ongoing condition to resolve, so a
caller distinguishing "open problem" from "one-shot positive event" must key
that off `type`, not this field.

### `POST /alerts/read-all`

Nutritionist-only (`alerts.view`). Marks the caller's **unread** alerts read
and returns how many changed:

```json
{ "updated": 7 }
```

Optional body (or query) filters, the same as the list's: `severity`
(`normal` | `important`) and `subscriber_id`. With none, every unread alert
on the caller's roster is marked. One `UPDATE` scoped exactly like
`GET /alerts` (`whereHas('subscriber')`), so another nutritionist's alerts
are never touched; a `subscriber_id` from another roster updates `0`.
Already-read alerts are left as they are. `422` for an unknown `severity`
or a `subscriber_id` that does not exist.

### `PATCH /alerts/{id}/read`

Marks one alert read. `{id}` is not scoped at route-binding time (`Alert`
carries no scope of its own), so ownership is re-checked explicitly inside
the controller against an UNSCOPED `Subscriber` lookup — using the scoped
`belongsTo` relation here would resolve to `null` for another
nutritionist's alert and crash rather than 404. Returns 404, not 403 — the
alert's existence is not confirmed to a caller who doesn't own it.

---

## Push Notifications (Sprint 5 · S5-06)

Firebase Cloud Messaging, sent server-side via the HTTP v1 API. No new
Composer dependency — `firebase/php-jwt` (already installed for this
project's own JWT auth) signs the RS256 service-account assertion; the
rest is two plain HTTP calls.

Configuration is one of three env vars, each supplying the service-account
JSON from Firebase console (Project settings → Service accounts → Generate
new private key):

- **`FIREBASE_CREDENTIALS_JSON_BASE64`** — the file's content, base64-
  encoded, one line. **Use this on Taqat/Dokku or any PaaS dashboard.**
  Not a theoretical precaution — setting the raw JSON directly as
  `FIREBASE_CREDENTIALS_JSON` on this project's own Taqat deployment
  **broke login and register outright**: the JSON is full of unescaped
  `"` characters, and Taqat's own env-var storage mangled the value badly
  enough to corrupt something read on every request, with no exception
  ever reaching the application log (the corruption happened before the
  app got a chance to). Base64 output is exactly `[A-Za-z0-9+/=]` —
  nothing in that alphabet can be mistaken for a quote, a delimiter, or
  anything else an env-var store might interpret specially.
- **`FIREBASE_CREDENTIALS_JSON`** — the raw file content, no encoding. A
  git-push PaaS build has nowhere to receive an uploaded file at all, and
  the credentials file is deliberately gitignored (see
  `storage/app/firebase`), so on a host that passes env vars through
  genuinely untouched this would work — but prefer the base64 form unless
  you've specifically confirmed that about your host.
- **`FIREBASE_CREDENTIALS_PATH`** — a file on local disk. Local dev only.

Precedence: base64 > raw json > path. All three blank, `FcmPushService`
and the reminder job fail closed: no push, no error, exactly the
`OPENAI_API_KEY`-blank pattern.

### `PUT /me/fcm-token`

The client's mobile app registers (or clears) its own device token.

```json
{ "fcm_token": "the device's FCM registration token" }
```

`fcm_token: null` clears it — how the app signals "stop sending here"
(logout, denied notification permission), distinct from never having
called this endpoint. Gated on `role:client` directly, not a permission —
the PRD matrix has no "register my own device" entry, same reasoning as
the nutritionist-profile endpoint's `role:nutritionist` gate.

**204** on success, no body.

The server also clears the token when sessions end (BE-10): a nutritionist's
credential reset, a password reset by email, a sign-in link being used,
archiving the patient, and `POST /auth/logout` of the user's last open
session. `PUT /me/password` keeps it (that device stays signed in). The app
sends the token again on every start and sign-in, as it already does.

### Daily reminder job — `notifications:send-log-reminders`

Scheduled at 20:00. Pushes to every **active** client who:
- has not logged today (`last_logged_at` null or before today's start —
  the same definition `DashboardController`'s "not logged today" count
  already uses, so the two can't quietly disagree), **and**
- has a registered `fcm_token`.

> ⚠️ **Distinct from S5-01's `no_log` alert.** That alert tells the
> **nutritionist** after 3 quiet days. This reminds the **client**, same
> day. Different audience, different trigger, deliberately not merged.

> ⚠️ **20:00 is a placeholder**, not a documented time. Late enough that
> "hasn't logged today" is a real signal rather than a nag at breakfast;
> early enough to leave time to log before midnight resets what "today"
> means.

One recipient's send failing (bad token, FCM unreachable) does not stop
the rest — same per-recipient isolation as `alerts:evaluate`.

### Operational note

Both `alerts:evaluate` and this job need Taqat's own system cron running
`php artisan schedule:run` every minute — Laravel's scheduler is inert on
its own without one.

---

## AI Weekly Summary (Sprint 5 · S5-03/S5-04/S5-05)

FR-21: a short natural-language progress note per client, generated
weekly. Reuses `OpenAiCompatibleClient` (Sprint 3) — same provider client,
same fail-closed contract, a new prompt over a different payload.

Scheduled `ai-summaries:generate-weekly`, Mondays 07:00, summarising the
week that just closed (Mon-Sun) so every log for it has already landed.
One client's failure never stops the rest (same isolation as
`alerts:evaluate` and `notifications:send-log-reminders`).

It is written in the language its nutritionist last used the dashboard in
(`users.locale`, from `Accept-Language: ar` or `en`, exactly; Arabic until one is
known). A summary already written keeps its language.

### `GET /clients/{id}/ai-summaries`

Nutritionist-only (`ai_summary.view`), paginated, newest week first.

```json
{
  "id": 8,
  "week_start": "2026-09-08",
  "summary_text": "سُجّلت وجبات في 5 من 7 أيام هذا الأسبوع. 72% من الأصناف المسجّلة كانت ضمن الخطة، ولا تشمل هذه النسبة الأيام دون تسجيل.",
  "is_fallback": false,
  "generated_at": "2026-09-15T07:00:00+00:00"
}
```

> ⚠️ **`is_fallback` is not in SRS §2.4's field list.** Added for the same
> reason `is_ai_draft` exists on meal plans (BR-6/BR-10): a real LLM
> write-up and the S5-05 templated fallback must not read identically to
> the nutritionist. The fallback is deterministic, built directly from
> this week's own adherence/alert/weight numbers — never a network call,
> never fails.

### What the LLM is given, and isn't

Only numbers this system already computed and trusts: logged days of the
week, logged / on-plan / off-plan foods, the on-plan share this week and the
week before, its direction status, a count of alerts by type, and a signed
weight change in kg. **Never** the client's name, conditions,
medications, or any other health-profile field — the summary is about
*logging behaviour and progress*, not a clinical assessment, and the
system prompt explicitly forbids medical or dietary advice.

> ⚠️ **BR-6's enforcement model doesn't fully transfer to prose.** For
> meal-plan food choices, "clinical safety enforced in code, never left to
> prompt instructions" means something checkable: a `food_id` either
> exists in the safe list or it doesn't. Free text has no equivalent
> ground truth. What IS enforced in code: the input is restricted to
> trusted numbers (nothing free-text goes in), and the output is
> length-bounded and rejected as a whole if malformed. What is NOT
> mechanically verifiable: whether the model actually stayed inside
> "comment on behaviour, not advice" — that instruction is enforced by
> restricting the input and validating the output shape, not by any check
> that could catch prose drifting into advice. A real limitation, not
> silently treated as equivalent to S3-06's food_id validation.

### Exact and neutral, enforced in code

- The first sentence, "logged on N of 7 days", is always written by the server.
- When the week has `sufficient_data: false` (see the adherence endpoint) the
  model is not called: the note says the data is insufficient, with
  `is_fallback: true`.
- A model note is refused if it states a figure that was not given, praises or
  exaggerates, contradicts the recorded direction, or is not in the language it
  was asked for. It is asked for once more with the reason, then the template is used.

### Two real bugs found verifying this against production's actual database

Both were pre-existing or newly-introduced logic that passed the
SQLite-only test suite and broke on real MySQL — caught only because this
work was verified against a live MySQL database, not just `php artisan
test`:

1. **`AdherenceService::rateFor()`, broken since S4-03.** `Subscriber::
   mealLogs()` carries a default `orderByDesc('logged_at')`; mixing that
   into an aggregate `COUNT()`-only query with no `GROUP BY` is illegal on
   MySQL ("Mixing of GROUP columns... is illegal") but silently permitted
   by SQLite. Every call to `GET /clients/{id}/adherence` and
   `GET /clients/{id}/progress` has been throwing a 500 on real MySQL —
   including in production — since S4-03 shipped, invisible because the
   test suite never touches MySQL. Fixed with `->reorder()`, the same
   pattern already used for `bodyCompositionReadings()` in
   `ProgressController` (S4-04) — that relation carries an identical
   default order and was already fixed for it; this one was missed.
2. **`AiSummary` idempotency**, same class of bug as `MeasurementController`'s
   `recorded_at` lookup (S4-02): `updateOrCreate(['week_start' => ...])`
   against a `date`-cast column is not reliable across drivers. Fixed with
   the same `whereDate()` lookup pattern.

---

## Follow-up between sessions & notifications (Phase 2)

### Log kind (BR-9, stored)

Every meal log now carries **`log_kind`**: `planned` (the plan's item),
`alternative` (one of that item's alternatives) or `off_plan`. It is fixed
when the log is created, from the item it points at then, and never
re-derived. A plan edit that deletes and recreates items (e.g. «تعيين
كافتراضي», swapping a planned item with its alternative) nulls `meal_item_id`
on old logs but leaves their `log_kind` — so the badge and past adherence
don't change after the fact. BR-9/BR-14 count `planned` + `alternative` as
on-plan, exactly as before; `is_on_plan` follows `log_kind`. Existing rows
were backfilled from their link at migration time (a log whose item was
already deleted reads `off_plan`, as before).

### `GET /clients/{id}/meal-logs/daily?from=YYYY-MM-DD&to=YYYY-MM-DD`

The nutritionist's day-by-day meal log. Gate: `clients.manage`, own patient
(else `404`). Default: the last 7 days; at most 31 days (`422
range_too_large`, `max_days: 31`). Every day in the range, newest first, even
empty ones:

```json
{
  "from": "2026-09-29", "to": "2026-10-05",
  "days": [
    { "date": "2026-10-05", "planned_calories": 1650.0, "logged_calories": 1420.5,
      "logs": [ { "id": 81, "food": {"id": 3, "name_ar": "كبسة دجاج", "...": "..."}, "quantity_grams": 250,
                  "macros": {"calories": 412.5, "...": "..."}, "meal_type": "lunch", "log_kind": "alternative",
                  "is_on_plan": true, "logged_at": "2026-10-05T13:35:00+03:00", "is_late": false, "edited_at": null } ] }
  ]
}
```

Badges: `log_kind` → من الخطة / بديل / خارج الخطة; `is_late` → تسجيل متأخر;
`edited_at` → معدّلة. The calorie totals are the same as the progress chart's
`daily_calories`.

### Reviews (nutritionist)

Gate: `clients.manage`, own patient (`404` otherwise). Writes answer `409
follow_up_ended` while follow-up has ended; reading still works.

- `GET /clients/{id}/reviews` — newest first (plain array), same shape as
  the patient sees, with `acknowledged_at` and each task's `done_at`.
- `POST /clients/{id}/reviews` → `201`. Body:
  `{ rating?, note?, key_points?: string[], tasks?: [{title}] }`.
  `rating`: `on_track` | `small_adjustment` | `review_together`; `note` ≤ 2,000
  characters; ≤ 10 key points (≤ 300 each, blanks dropped); ≤ 10 tasks (title ≤
  200). At least one of them is required: else `422 review_empty`. The
  patient gets one notification («لديك ملاحظة جديدة من أخصائيك»).
- `PUT /clients/{id}/reviews/{reviewId}` — the whole review again. Tasks:
  send `{id, title}` to keep an existing task (its done state is kept), `{title}`
  for a new one; tasks left out are removed. If anything changed, `edited_at`
  is set and `acknowledged_at` cleared; if the patient had already pressed
  «فهمت», they get one notification (debounced 5 minutes per review).
- `DELETE /clients/{id}/reviews/{reviewId}` → `204`, tasks included.

### Notifications

All notifications go through one service. Each is an inbox row
(`patient_notifications`), written in the patient's `locale` (the inbox shows it in
the language its reader asks for), and pushed via
FCM only if: Firebase is configured, the patient has a device token, the
category is on (`system` always is), and it is not their quiet hours in their
timezone (`timezone`, else the server's `SCHEDULE_TIMEZONE`). Otherwise the row
records why (`push_skipped`: `not_configured`, `no_token`, `category_off`,
`quiet_hours`, `failed`) and is **never pushed later**.

| Event | Category | Type | Dedupe |
|---|---|---|---|
| Plan activated | `plan` | `plan_activated` | `plan:{planId}` |
| Active plan edited (a draft edit sends nothing) | `plan` | `plan_updated` | `plan:{planId}` (shared with activation) |
| Follow-up resumed (active patients only) | `system` | `follow_up_resumed` | — |
| New review | `nutritionist` | `review_new` | `review:{id}` |
| Review edited after «فهمت» | `nutritionist` | `review_updated` | `review:{id}` |
| 20:00 "nothing logged today" | `meals` | `log_reminder` | — |

**Debounce:** an event with the same dedupe key within 5 minutes of the last
one refreshes that row (unread again, `updated_at` now) and is not pushed
again — "activate, then edit two minutes later" is one notification.

**Privacy:** push titles/bodies are generic (`lang/{ar,en}/notifications.php`)
and the FCM data holds only ids; no note, weight or other health detail
leaves the server through Google.

Patient endpoints (`/me/reviews`, `/me/tasks/*`, `/me/notifications*`,
`/me/notification-preferences`) are listed under
[Patient app changes](#patient-app-changes). Deleting the patient (by the
nutritionist or `DELETE /me/account`) deletes their reviews, tasks,
notifications and preferences.

---

## Health profile records & proposals (Phase 2, Step 1)

Nutritionist (`clients.manage`, own patient; writes `409 follow_up_ended` while paused):

- `GET /clients/{id}/health-records` — goal, medications, allergies, pending proposals.
- `PUT /clients/{id}/goal` — same fields as the patient's goal `data`. Also sets the legacy `subscribers.goal` (`muscle_gain` → `weight_gain`; `health_energy`, `medical_condition`, `other` → `health_monitoring`, so no weight milestone fires) and `health_profiles.activity_level` (calorie needs recomputed).
- `POST|PUT|DELETE /clients/{id}/medications[/{medId}]` (delete archives), `POST /clients/{id}/medications/{medId}/review` `{note?}`.
- `POST|PUT|DELETE /clients/{id}/allergies[/{allergyId}]`.
- `GET /clients/{id}/proposals?status=pending|approved|rejected|withdrawn`.
- `POST /clients/{id}/proposals/{p}/approve` and `/reject` `{note?}`. Approving applies the change in one transaction; if the item changed after the proposal was made → `409 proposal_stale`; decided already → `409 proposal_not_pending`.
- `GET /clients` rows carry `pending_proposals_count`; `GET /dashboard/overview` carries `pending_proposals` and `appointments_today`.

Legacy: `PUT /clients/{id}/health-profile` still accepts the `medications` / `allergies` arrays from older clients, but never wipes structured data — items are matched by name (allergies by group), unchanged ones keep every structured field, new names are added, only names really missing are removed. Omit the arrays to leave the records alone. The JSON columns are rewritten from the records after every change.

AI draft: uses only approved data. Foods whose `allergens` intersect the patient's approved groups (all three classes) are excluded from both the AI menu and the rule-based fallback; `other` free text keeps the name match. The draft response carries `warnings: ["pending_allergy_proposal"]` while an allergy proposal is pending.

## Appointments (Phase 2, Step 2)

Nutritionist (`clients.manage`):

- `GET|PUT /me/availability` `{windows: [{weekday (0 = Sunday), start, end}], days_off: [Y-m-d], meeting_link?}`. Times in the nutritionist's **clinic zone** (X-01: her `timezone` on `/me/nutritionist-profile`, else `SCHEDULE_TIMEZONE`), returned as `timezone` on availability, every slots response, and in the offset of each appointment's `starts_at`/`ends_at`; on 15-minute boundaries (`422` otherwise; `window_invalid` if end ≤ start).
- `GET /appointments?from&to` (default the next 14 days), each with `patient {id, name, code}`.
- `GET /appointments?subscriber_id=` — one patient's appointments; a patient of another nutritionist simply matches nothing (empty list).
- `GET /clients/{id}/appointments/slots?type=` — free times to book a **new** appointment with this patient: the nutritionist's own calendar, **no 12-hour lead**. Same shape as `GET /me/appointments/slots`.
- `POST /clients/{id}/appointments` `{type, starts_at, channel, topics?, note?}` — same body as the patient's own `POST /me/appointments` (above). The nutritionist books directly instead of waiting on the patient app (e.g. after a phone call); same rules (availability, overlap, one upcoming appointment, `409 follow_up_ended` while paused) except the 12-hour lead. **201**, same shape as `GET /appointments`. The patient is notified once (`type: appointment_booked`).
- `GET /appointments/{id}/slots` — free start times to move that appointment to: its own type and duration, its own cells not counted as taken, **no 12-hour lead**. Same shape as `GET /me/appointments/slots` (`type`, `duration_minutes`, `timezone`, `video_available`, `days`). `404` for another nutritionist's appointment.
- `PATCH /appointments/{id}` `{starts_at}` — the 12-hour rule is waived, availability and overlap are not (`422 slot_unavailable`); the patient is notified once.
- `POST /appointments/{id}/cancel` `{reason?}` (patient notified).
- `POST /appointments/{id}/complete` and `/no-show` — only once the appointment has started: before `starts_at`, `409 appointment_not_started`.

Notification keys are per type (`appointment:{id}:{type}`): moves within 5 minutes merge into one row, but a cancellation right after a move is its own row and push.

No double booking: each appointment holds its 15-minute cells under a unique (nutritionist, cell) index, inside a transaction that locks the nutritionist row (`409 slot_taken` on a race). Ending follow-up cancels future appointments (`cancelled_by: system`) and notifies once; deleting the patient removes them.

## Foods: allergens and shopping section (Phase 2, Steps 1 & 3)

Every food carries `allergens` (subset of `tree_nuts, peanuts, milk_lactose, egg, wheat_gluten, sesame, fish, shellfish, soy`) and `shopping_section`. Sources: `database/data/food_tags_curated.csv` (curated Arabic dishes and Arabic-named items, by hand), USDA SR Legacy food category (`database/data/usda_fdc_categories.csv`, FoodData Central SR Legacy, April 2018) plus name rules for the rest; new foods are tagged on creation. The admin can edit both on `PUT /admin/foods/{id}` (`allergens[]`, `shopping_section`) without the in-use confirmation, which only nutrition values need.

## Pre-launch: rate limits, days, readings (B2, B3, B4, C)

- **Rate limits** (each its own counter): login 10/min per address + account and 60/min per address; refresh 30/min per refresh token and 300/min per address; register, Google, forgot-password, reset-password and invite-activate 10/10/5/10/10 per minute per address; `PUT /me/password` 10/min per user; `POST /clients/{id}/reset-password` 20/min per nutritionist. Before, one counter was shared by all of them. Behind the proxy these are per real client only once `TRUSTED_PROXIES` is set.
- **Clinic readings (B3):** `POST /me/measurements` only ever looks up the patient's own `self-reported` reading of that date; it never modifies a `clinic-analyser` row. Both can share a date; lists order by date, then id.
- **Readings and midnight (B4):** `recorded_at` is validated against **today in `SCHEDULE_TIMEZONE`**, as are its default and the late / too-old day counts.
- **Days (Part C):** every server-side "day" is a clinic-timezone day: the `from`/`to` of `/me/meal-logs`, `/clients/{id}/meal-logs/daily`, adherence and progress windows, `daily_calories`, the calories-exceeded streak, the 20:00 reminder's "today", the home counter «لم يسجّلوا اليوم» and the weekly summary's week. Timestamps are unchanged (ISO 8601 with offset). A meal at 01:30 Gaza time belongs to that day; before, it counted on the previous (UTC) day.
- **Goals (B10/B12):** see `POST /clients`. `php artisan health-records:fix-initial-goals [--before=<deploy time>] [--apply]` (dry run by default) recovers goals saved as `other` by the earlier bug, for rows never edited; edited ones are only listed.
