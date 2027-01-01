# API на Конто КРСТЕ — договор

Ова е **единственото место каде серверот и локалната апликација се договараат.**
Нова рута прво се запишува тука, па дури потоа се пишува кодот.

- План и фази: [../SMETKOVODSTVO-PLAN.md](../SMETKOVODSTVO-PLAN.md)
- Код на серверот: `routes/api.php`, `app/Http/Controllers/Api/`
- Код на клиентот: `lokalna-app/`

Состојба: **сите модули** (сервер 0.9.0, апликација 1.0.0). Јадрото е во §3.1–3.8,
модулите во §3.9–3.15, приемот од ЕРП-от е посебен договор: [KONEKTOR.md](KONEKTOR.md).

---

## 1. Правила што важат за сè

1. **Серверот е мозок, апликацијата е уста и очи.** Салдо, збир, ДДВ, курс,
   реден број на налог — сè смета серверот. Апликацијата прикажува готови броеви.
2. **Секое барање во рамки на фирма носи `X-Firm`.** Нема „стандардна фирма“ —
   книжење во погрешна фирма е најскапата грешка, па серверот одбива да
   погодува. Дозволите се по фирма (улогата е врзана за паровот корисник–фирма).
3. **100% онлајн.** Нема локална база ни ред за качување.
4. **Прокнижено не се брише ниту менува** — само сторно (409 `locked`).

---

## 2. Основа

| | |
|---|---|
| Основна адреса | `https://konto.krste.mk/api/v1/` (локално `http://127.0.0.1:8010/api/v1/`) |
| Формат | JSON, `snake_case`, датуми `YYYY-MM-DD`, пари како број со 2 децимали |
| Најава | `Authorization: Bearer <токен>` (Sanctum, без истек; одземање рачно) |
| Верзија на апликацијата | `X-App-Version: 1.0.0` — постара од `local_app_min` добива 426 |
| Фирма | `X-Firm: <id>` — за сите рути означени со 🏢 |
| Секогаш | `Accept: application/json` |

### Грешки

Секоја грешка е JSON `{ "error": "<код>", "message": "<реченица на македонски>" }`.

| HTTP | `error` | Кога |
|---|---|---|
| 400 | `firm_required` | рута 🏢 без `X-Firm` |
| 401 | `unauthenticated` | нема токен, или е одземен |
| 401 | `invalid_credentials` | погрешна е-пошта или лозинка при најава |
| 403 | `forbidden` | улогата не дозволува (преглед или запишување) |
| 403 | `firm_forbidden` | корисникот нема пристап до таа фирма (или фирмата не постои — не се кажува што од двете) |
| 403 | `inactive` | корисникот е деактивиран |
| 404 | `not_found` | записот не постои |
| 409 | `locked` | прокнижен налог или документ (бришење, измена, повторно книжење), втор сторно |
| 409 | `stale` | некој друг го сменил записот откако е отворен (пратен `updated_at` ≠ сегашниот) |
| 422 | `validation` | + `errors: {поле: [пораки]}`. Правилата на книжењето (Д ≠ П, заклучен период, конто без клиент…) се исто 422, клучот е `lines.N.поле`, `lines` или `date` |
| 429 | — | повеќе од 10 обиди за најава во минута |
| 426 | `client_outdated` | + `need`, `have`, `latest` |
| 503 | `schema_outdated` | базата заостанува зад кодот; читањето поминува, запишувањето не |

---

## 3. Рути

### 3.1 Без најава

#### `GET ping`

```json
{ "ok": true, "server": { "version": "0.1.0", "api_version": "v1",
  "local_app": "0.1.0", "local_app_min": "0.1.0", "time": "2026-10-01T10:00:00+02:00" } }
```

Евтин, не ја допира базата. Апликацијата го вика на неколку секунди.

#### `POST login`

Барање: `{ "email", "password", "device_name" }`
Одговор: `{ "token", "user": <профил>, "firms": [<фирма>…], "server": {…} }`

Повторна најава од ист уред (`device_name`) го брише стариот токен.

Привремена лозинка (под 10 знаци) → `403 password_change_required`: прво се поставува своја на веб (`/lozinka`).

### 3.2 Со најава

#### `GET me` → `{ "user", "firms", "server" }`

**Профил:**

```json
{ "id": 1, "name": "…", "email": "…", "is_super": false }
```

**Фирма** (во `firms` — само фирмите до кои корисникот има пристап; главниот
администратор ги гледа сите):

```json
{ "id": 1, "name": "…", "short_name": "…", "tax_id": "40…", "reg_no": "…",
  "vat_period": "month", "is_active": true,
  "role": "Сметководител", "permissions": ["journal", "journal.write", "cards", "…"] }
```

`permissions` е рамна листа клучеви (§4) — менито во апликацијата се гради од неа.

#### `POST logout`

Го брише САМО токенот со кој е направен повикот.

#### 🏢 `GET firm`

Тековната фирма (од `X-Firm`) во истиот облик како во `firms`. Апликацијата
го вика по избор на фирма — потврда дека изборот важи.

### 3.3 Систем — само главен администратор (`is_super`)

Не е по фирма, нема `X-Firm`.

| Рута | Што |
|---|---|
| `GET system/schema` | состојба на базата: `pending`, `ahead`, `applied` (број), `head`, `guard_on`, `paused_till`, `database`, `db_guard` (дали тригерите што ги чуваат прокнижените налози постојат) |
| `POST system/schema/migrate` | ги извршува миграциите (со заклучување против двојно пуштање) → `{ ok, message, output }` |
| `GET start-over` · `POST start-over` `{word: "ИЗБРИШИ"}` | (X-Firm, главен администратор) ги празни книгите на фирмата, со што сè во Крсте е пак „за книжење“; само во пробниот период, инаку 409. GET кажува што се брише (`delete`, `keep`, `allowed`) |
| `POST system/schema/pause` · `resume` | стражарот 30 мин. исклучен / пак вклучен |
| `GET system/firms` | сите фирми |
| `POST system/firms` | нова фирма: `name`*, `short_name`, `tax_id`* (ЕДБ, 13 цифри), `reg_no` (ЕМБС), `activity_code` (НКД), `size` (`micro`/`small`/`medium`/`large`), `vat_period`* (`month`/`quarter`), `address`, `is_active` |
| `PUT system/firms/{id}` | измена, истите полиња |
| `GET system/roles` | улоги + каталог на дозволи (`catalog`: групи → клуч → натпис, `readonly`: клучеви без „.write“) |
| `POST system/roles` · `PUT system/roles/{id}` | `name`*, `permissions` (листа клучеви од каталогот) |
| `GET system/users` | корисници со нивните фирми и улоги, и `devices` (пријавени уреди: `id`, `name`, `last_used_at`, `last_ip`, `app_version`) |
| `POST system/users` | `name`*, `email`*, `password`* (најмалку 10 знаци), `is_super`, `is_active`, `firms`: `[{ "firm_id", "role_id" }]` |
| `PUT system/users/{id}` | исто; `password` незадолжителна (празно = не се менува). Деактивирање или нова лозинка ги брише токените на корисникот. |
| `DELETE system/users/{id}/devices/{token_id}` | одземање пристап на еден уред |

Сам себеси главниот администратор не може да се деактивира ни да си го одземе
`is_super` — инаку системот останува без никој што може да го врати.

### 3.4 Шифрарници 🏢

#### Конто

```json
{ "id": 7, "code": "1200", "name": "Купувачи — земја", "level": "analytic",
  "is_statutory": false, "is_postable": true, "needs_partner": true,
  "needs_cost_center": false, "is_active": true, "used": true }
```

`level`: `class` (1 цифра), `group` (2), `synthetic` (3), `analytic` (4–8).
Класите, групите и синтетиката (`is_statutory`) доаѓаат од Правилникот 174/2011
при создавање на фирмата. **Се книжи само на `is_postable`**: конто од 3+ цифри
без подконта.

| Рута | Дозвола | Што |
|---|---|---|
| `GET accounts?q=&postable=1&active=1` | `accounts` | цел план (без страници); `q` бара во шифра и име |
| `POST accounts` | `accounts.write` | аналитика: `code`* (4–8 цифри, почнува со постоечка синтетика), `name`*, `needs_partner`, `needs_cost_center` (стандардно од родителот). Одбива ако родителот веќе има книжење — салдото би останало на конто што повеќе не се книжи. |
| `PUT accounts/{id}` | `accounts.write` | `name` (не за законските), `needs_partner`, `needs_cost_center`, `is_active`. Шифрата не се менува никогаш. |
| `DELETE accounts/{id}` | `accounts.write` | само аналитика без книжење и без подконта |

#### Клиент

```json
{ "id": 3, "name": "…", "full_name": null, "tax_id": "4030…", "address": "…", "city": "…",
  "country": "MK", "erp_customer_id": null, "is_active": true, "used": false }
```

| Рута | Дозвола | Што |
|---|---|---|
| `GET partners?q=&page=` | `partners` | `q` — назив (кирилица или латиница), ЕДБ или телефон; `per_page` (100, до 500), `meta: {page, per_page, total, last_page}` |
| `POST partners` · `PUT partners/{id}` | `partners.write` | `name`*, `tax_id` (13 цифри, единствен во фирмата), `address`, `city`, `country` (2 букви; `XX` = странски, земјата не е внесена), `full_name`, `is_active` |
| `DELETE partners/{id}` | `partners.write` | само без книжење |

#### Место на трошок — `{ id, code, name, is_active }`

`GET cost-centers` (`accounts`), `POST` · `PUT cost-centers/{id}` · `DELETE cost-centers/{id}` (`accounts.write`; бришење само без книжење).

#### Видови налози — `GET journal-types` (`journal`)

`[{ "id", "code": "ИФ", "name": "Излезни фактури", "is_opening": false }]` —
ПС (почетна состојба, `is_opening`), ИФ, ВФ, ИЗ (изводи), БЛ (благајна), КЛ (калкулации), МП (дневен пазар), КП (компензации),
КР (курсни разлики, камати), ОС (основни средства), ПЛ (плати), ДД (ДДВ пријава), РН (рачен), ЗТ (затворање).

### 3.5 Налози за книжење 🏢 (`journal`)

```json
{ "id": 41, "type": { "id": 2, "code": "ИФ", "name": "Излезни фактури" },
  "number": 12, "label": "ИФ-12/2027", "date": "2027-01-14", "year": 2027,
  "description": "…", "status": "posted", "posting_seq": 118,
  "posted_at": "…", "posted_by": "…", "created_by": "…",
  "storno_of_id": null, "stornoed_by_id": null,
  "total_debit": 12390.00, "total_credit": 12390.00, "balanced": true,
  "lines": [
    { "id": 1, "line_no": 1, "account": { "id": 7, "code": "1200", "name": "…" },
      "partner": { "id": 3, "name": "…" }, "cost_center": null,
      "doc_number": "Ф-123", "doc_date": "2027-01-14", "due_date": "2027-02-13",
      "debit": 12390.00, "credit": 0, "description": "…" } ] }
```

- **Нацрт** (`draft`): нема број, `label` = „Нацрт #41“. Може да не е во рамнотежа. Се менува и брише.
- **Прокнижен** (`posted`): добива `number` (по вид и година) и `posting_seq`
  (реден број во дневникот, по фирма и година) — **без дупки**, во моментот на
  книжење. Не се менува, не се брише.
- **Сторно** е „црвено“: нов прокнижен налог со ИСТИТЕ конта и страни и
  **негативни** износи. Прометот не се надува, а салдото се враќа.

| Рута | Што |
|---|---|
| `GET journal?status=&type=&from=&to=&q=&page=` | список без ставки; `per_page` (100, до 500) |
| `GET journal/{id}` | налог со ставки |
| `POST journal` | нов нацрт: `journal_type_id`*, `date`*, `description`, `lines`: `[{ account_id*, partner_id, cost_center_id, doc_number, doc_date, due_date, debit, credit, description }]`. Со `"post": true` — зачувај и прокнижи атомски. |
| `PUT journal/{id}` | измена на нацрт (ставките се заменуваат цели); прокнижен → 409 |
| `DELETE journal/{id}` | само нацрт; прокнижен → 409 |
| `POST journal/{id}/post` | книжење |
| `POST journal/{id}/storno` | `{ date, description }` — `date` стандардно е датумот на оригиналот; ако тој период е заклучен, мора да се даде датум во отворен период. Втор сторно или сторно на сторно → 409. |

**Правила при книжење** (422): најмалку две ставки; секоја ставка има ИЛИ должи
ИЛИ побарува (не двете, не нула); Σ должи = Σ побарува до стотинка; контото е
активно и за книжење; клиент кога контото го бара; место на трошок кога го
бара; датумот не е во заклучен период. Нацрт во заклучен период не се ни зачувува.

### 3.6 Периоди 🏢 (`closing`)

| Рута | Што |
|---|---|
| `GET periods?year=2027` | `[{ month, locked, locked_at, locked_by }]` × 12 |
| `POST periods/lock` · `POST periods/unlock` | `{ year, month }`. Во заклучен месец нема книжење ни сторно со датум во него. |

### 3.7 Отворени ставки 🏢

Ставка = прокнижена ставка на конто што бара клиент. Знак: `amount` = должи − побарува
(сторно ставка има спротивен знак). Се затвораат две ставки на ИСТО конто и
ИСТ клиент со спротивни знаци.

| Рута | Дозвола | Што |
|---|---|---|
| `GET open-items?partner_id=*&account_id=&all=` | `cards` | `[{ line_id, label, date, account, doc_number, due_date, amount, matched, remaining, currency, fc_amount, fc_remaining }]` — без `all` само `remaining ≠ 0`; кај девизна ставка се врзува по `fc_remaining` |
| `POST open-items/match` | `journal.write` | `{ line_id, other_line_id, amount }` — `amount` стандардно колку што може (помалиот остаток). Две ставки во иста валута → по девизниот износ, `amount` се игнорира; разликата се книжи и `entry: { id, label }` е налогот (инаку `null`) |
| `DELETE open-items/match/{id}` | `journal.write` | отворање |

Сторно автоматски ги отвора затворањата на оригиналот и го затвора оригиналот
со својата сторно ставка.

### 3.8 Извештаи и картички 🏢

Периодот е во рамки на една година (`from`, `to`; стандардно од 1 јануари до денес).
**Почетна состојба** = налози од вид ПС + сè во таа година пред `from`.
**Промет** = сè друго во `from`–`to`.

| Рута | Дозвола | Што |
|---|---|---|
| `GET reports/trial-balance?from=&to=&level=` | `reports` | бруто биланс. `level`: `analytic` (стандард), `synthetic`, `group`, `class`. Редови: `code, name, level, opening_debit, opening_credit, debit, credit, total_debit, total_credit, balance_debit, balance_credit`; плус `totals` во ист облик |
| `GET reports/journal-book?from=&to=` | `reports` | дневник: прокнижени налози по `posting_seq`, со ставки |
| `GET reports/general-ledger?from=&to=&account_id=` | `reports` | главна книга: по конто — почетна, ставки, промет, салдо |
| `GET reports/integrity` | `reports` | `{ chain_ok, checked, broken_at, db_guard }` — синџирот на хешови на прокнижените налози и дали заштитата во базата (тригери) постои |
| `GET cards/account/{id}?from=&to=&partner_id=` | `cards` | `{ account, opening: {debit, credit, balance}, lines: [{ entry_id, label, posting_seq, date, doc_number, partner, description, debit, credit, balance }], totals }`. За синтетика ги опфаќа и подконтата. |
| `GET cards/partner/{id}?from=&to=&account_id=` | `cards` | истото по клиент; секој ред носи и `account` |

### 3.9 Ресурси — еден облик за сите модули 🏢

`/api/v1/r/<клуч>`; дозволата е по ресурс, за запишување `<дозвола>.write`.

| Рута | Што |
|---|---|
| `GET r/<клуч>?q=&from=&to=&status=&page=&per_page=` | `{ data, meta: {page, per_page, total, count, last_page}, filters }` — `filters` ги носи изборите за формата (видови, сметки, шифри…) |
| `GET r/<клуч>/{id}` | `{ data }` — цел запис со ставки и `updated_at` |
| `POST r/<клуч>` | нов запис → 201 `{ message, data }` |
| `PUT r/<клуч>/{id}` | измена; со `updated_at` од отворањето → 409 `stale` ако во меѓувреме е сменет |
| `DELETE r/<клуч>/{id}` | бришење; прокнижено → 409 `locked` |
| `POST r/<клуч>/{id}/<дејство>` | дејство врз запис |
| `POST r/<клуч>/-/<дејство>` | дејство без запис (повеќе одеднаш, увоз) |

| Клуч | Дозвола | Дејства врз запис | Дејства без запис |
|---|---|---|---|
| `invoices-out` | `invoices` | `preview` · `post` · `check` · `ignore` · `restore` | `preview` · `post` |
| `invoices-in` | `invoices` | исто + `arrange` (само од Крсте) | исто |
| `stock-docs` | `stock_docs` | исто | исто |
| `settlements` | `settlements` | исто | исто |
| `inbox` | `inbox` | исто (сите видови што чекаат) + `return` · `arrange` | исто |
| `bank-accounts` | `bank` | — | — |
| `bank-statements` | `bank` | `preview` · `post` | `import` (`{ content, name }` = оригиналните бајти во base64, или `{ raw }` текст) · `post` (`{ ids }`); износите се во валутата на сметката, `rate_note` кај девизна; изводот мора да е во иста валута со сметката. `original` = чуваната датотека, `GET bank-statements/{id}/original` ја дава. `from_bank` = од банката: сметка, `number`, `date`, салда и `direction/amount/purpose/code/cp_name/cp_account/reference` на ставките не се менуваат (422), ставка само се дели со ист збир; `rows[].bank_line` = од која ставка на банката е редот. `rows[].netted` = задржано од приливот: пар прилив + одлив со ист износ, надвор од прометот на сметката |
| `bank-rules` | `bank` | — | — |
| `cash-desks` | `cash` | — | — |
| `cash-vouchers` | `cash` | — | `preview-day` · `post-day` |
| `rates` | `bank` | — | `fetch` (НБРСМ); филтер `currency=EUR` или `main` (EUR, USD, GBP, CHF) |
| `payment-orders` | `payment_orders` | `sent` · `unsent` | `preview-open` · `from-open` · `from-payroll` · `from-vat` · `preview-export` |
| `fixed-assets` · `small-inventory` | `fixed_assets` | `dispose` | — |
| `depreciation-runs` | `fixed_assets` | `preview` · `post` | — |
| `employees` | `payroll` | — | — |
| `payrolls` | `payroll` | `preview` · `post` · `preview-mpin` | — |
| `parameters` | `setup` | `confirm` | — |
| `tax-codes` | `setup` | — | — |
| `posting-accounts` | `setup` | — | `preview-list` · `set` |
| `filings` | `vat` | — | — |
| `audit` | `audit` | — | — |

- **`preview`** = точно налогот што ќе се книжи: `{ lines, vat, total_debit, total_credit, balanced }`.
  Не запишува; `post` ја вика истата класа, па не може да се разликуваат.
- Дејство што почнува со `preview` не се запишува во дневникот на дејства; сите други да.
- `post` без запис: `{ ids: […] }` → `{ message, posted, errors: [{id, label, message}] }`.
- **Документ** (фактури, материјално, пресметки): `kind`, `number`, `date`, `tax_date`, `due_date`, `partner_id`,
  `currency`, `rate`, `description`, `data`, `rows: [{ code, description, account_id, partner_id, cost_center_id,
  tax_code_id, side, stock, base, vat, cost, shelf, shelf_vat, match_line_id }]`. Видовите и `code` по вид се во
  `filters.kinds` и во [KONEKTOR.md](KONEKTOR.md).

### 3.10 Почетна и избирачи 🏢

`GET home` (бројки, рокови, што чека — по дозволите), `GET lookup/accounts|partners|cost-centers`,
`GET lookup/open-items?partner_id=*&account_id=`, `GET confirmations` (`setup`; сè што програмата претпоставила).

Прашања: `questions` во `home` (отворени што корисникот смее да ги одговори) и во `confirmations` (сите) = `[{ id, side, side_name, phase, title, body, proposal, can_answer, answered, answer, answered_by, answered_at, comments }]`. `POST questions/{id}/answer` `{ body }` — без `body` се потврдува `proposal` (без предлог → 422); `POST questions/{id}/reopen`. Туѓо прашање → 403. Двата враќаат `{ questions }` (сите).

### 3.11 Извештаи 🏢

`GET izvestai` — каталог по дозволите на корисникот. `GET izvestai/{клуч}?format=json|html|xlsx&…` — ист опис за
екран, печат и Excel: `{ title, subtitle, sections: [{ title, text, columns: [{key, text, type}], rows, totals }], notes }`.
`type`: `text`, `date`, `money`, `int`, `pct`, `rate`, `right`; ред со `_b` е задебелен.

Клучеви: `bruto`, `dnevnik`, `glavna`, `karticka-konto`, `karticka-partner`, `mesta`, `rezultat`, `nalog` · `starosna`,
`otvoreni`, `ios`, `opomena`, `kamata`, `dokument` · `kif`, `kuf`, `ddv04`, `clen32a` · `blagajna`, `uplatnica`, `izvod`,
`banka-promet`, `nalozi`, `kursna`, `kursni-razliki` · `sredstva`, `amortizacija`, `sredstva-popis`, `siten`, `sredstvo` ·
`plata`, `listici`, `plata-isplata`, `plata-godina` · `bs`, `bu`, `de`, `spd`, `beleski`, `db`, `dbvp`, `akontacija`.

### 3.12 Обрасци, ДДВ, затворање 🏢

| Рута | Дозвола | Што |
|---|---|---|
| `GET forms/{ddv04\|bs\|bu\|de\|db\|dbvp}?year=\|period=` | `vat` / `closing` | полиња `{ field, label, value, previous, source, note }` + `checks` |
| `PUT forms/{образец}` | `.write` | `{ year/period, field, value, note }`; `value: null` = назад од книгите |
| `POST forms/{образец}/file` | `closing.write` | означи поднесен (се чува верзија) |
| `GET vat/periods?year=` · `POST vat/submit` | `vat` | периоди; `{ period, note }` ја запишува пријавата и го книжи периодот |
| `GET closing/month?year=&month=` · `POST closing/month/step` | `closing` | проверки; рачно штиклирање |
| `GET closing/year?year=` · `POST closing/year/{closing_tax\|closing\|opening\|transfer}` | `closing` | `{ year, preview }` — чекори по ред |
| `GET lookup/rate?currency=&date=` | — | `{ rate, note }` — курс точно за денот и од каде е; `rate: null` кога го нема. Документ во валута носи `rate_note` и `total_mkd` |
| `POST exchange-differences` | `bank` | `{ date, preview }` курсни разлики |

### 3.13 Прилози 🏢

`GET attachments?owner_type=&owner_id=`, `POST attachments?owner_type=&owner_id=&name=` (телото е датотеката, до 15 MB),
`GET attachments/{id}`, `DELETE attachments/{id}`. Дозволата е онаа на записот.

### 3.14 Ажурирање на апликацијата

`GET app/update` → `{ available, version, date, size, sha256, notes, local_app, local_app_min }`, `GET app/package` → zip. Објава (само `build.py`, со клуч
`PAKETI_KLUC` во заглавие): `paketi/smetkovodstvo` — `GET /`, `POST pochni`, `POST del` (по 1 MB), `POST zavrshi`.
Се нуди само пакет што НЕ е понов од `local_app` — затоа пакетот смее да се качи пред кодот.

### 3.15 Преземање од Управник КРСТЕ 🏢

Видови: `customer`, `item` (дозвола `partners`) и документите `sales_invoice`, `purchase_invoice` (дозвола `inbox`) — договорот со ЕРП-от е во `KONEKTOR.md`.

Сметководството влече од `GET {ерп}/api/v1/smetkovodstvo/*` со клуч; ништо не влегува без `import`.

| Рута | Дозвола | Што |
|---|---|---|
| `GET krste` | `partners` | `{ connected, url, last_sync_at, last_error, trial, kinds: [{ key, label, screen, doc, new, changed, rest, skipped, imported }] }`; истото е и во `GET home` → `krste` |
| `PUT krste/connection` · `DELETE …` | главен администратор | `{ url, token }` — се проверува веднаш (клуч и ист ЕДБ); празен `token` = останува стариот; клучот никогаш не се враќа |
| `POST krste/refresh` | `partners.write` | `{ documents? }` (`true` = само документите, брзо) → ги чита списоците одново → како `GET krste`; 422 кога Крсте не одговара |
| `GET krste/{customer\|item}?status=&q=&page=` | `partners` | `[{ id, external_id, data, note, gone }]`; `per_page` (100, до 500) |
| `POST krste/{вид}/import` | `partners.write` | `{ status, ids? }` → `{ message, imported, errors: [{ label, message }] }`; без `ids` — сите во таа состојба |
| `POST krste/{customer\|item}/skip` | `partners.write` | `{ ids, skip }`; фактура и извод не се прескокнуваат (422) — се трга „Книжи“ во ЕРП-от |
| `GET krste/sales_invoice` · `POST …/import` | `inbox` · `inbox.write` | ист облик; увезена фактура чека во `r/inbox`; во ЕРП-от се заклучува дури со `r/inbox/{id}/post` (409 кога е сменета, тргната или Крсте не одговара). Редот во `r/inbox` носи `erp_note` |
| `GET krste/purchase_invoice` … | `inbox` · `inbox.write` | исто; одбива без број од добавувачот и девизна од домашен добавувач. Курсот е НБРСМ, оној од ЕРП-от е во `data.erp_rate` |
| `GET krste/bank_statement` · `POST …/import` | `bank` · `bank.write` | увозот е по 25 (`remaining` = уште колку; повикај пак); без оригинал не влегува; веќе внесен извод само се дополнува. `chain` во `GET krste` = ЕРП-от дава „Книжи“ и за изводи: тогаш книжењето го заклучува таму, а `POST r/bank-statements/{id}/return` го враќа (тука се брише) |
| `POST r/inbox/{id}/arrange` (и `r/invoices-in/…`) | `….write` | „Распореди“: `{tax_date?, rows: [{id, code, account_id?, cost_center_id?, tax_code_id}]}`; износите не се менуваат, кај `С`/`А` шифра ДДВ-то го пресметува серверот. Редот во списокот носи `unset` (колку ставки чекаат) и `foreign`; филтер `origin=domestic\|foreign` |
| `POST r/inbox/{id}/return` | `inbox.write` | назад во ЕРП-от: прокнижениот се сторнира, таму се отклучува; прокнижен по пробниот период → 409 |

`status`: `new` (со документ во Крсте, или создаден по првото преземање), `changed`, `rest` (без ниеден документ),
`skipped`, `imported`; `rest` и `skipped` ги има само кај `customer` и `item`. Артиклите се ресурс `r/items` (дозвола `partners`): `code`*, `name`*, `unit`, `vat_rate`,
`kind` (`goods`, `product`, `service`), `category`, `barcode`, `is_active`.

### 3.16 Систем — бекап (само главен администратор)

`GET system/backup/download` (SQL), `GET system/attachments?after=<ид>` и `GET system/attachments/{id}` — SQL бекапот ги
нема прилозите, апликацијата ги огледува новите покрај него.

---

## 4. Каталог на дозволи

| Група | Клуч | Што | Само преглед |
|---|---|---|---|
| Книговодство | `journal` | Налози за книжење | |
| | `inbox` | Сандаче (документи од ЕРП) | |
| | `accounts` | Контен план | |
| | `partners` | Клиенти и артикли | |
| Документи | `invoices` | Излезни и влезни фактури | |
| | `stock_docs` | Материјално и дневен пазар | |
| | `settlements` | Компензации, цесии, отписи | |
| Пари | `bank` | Банка, изводи, курсна листа | |
| | `cash` | Благајна | |
| | `payment_orders` | Налози за плаќање | |
| Прегледи | `cards` | Картички (конто, клиент) | ✓ |
| | `reports` | Бруто биланс, дневник, главна книга | ✓ |
| ДДВ | `vat` | КИФ, КУФ, ДДВ-04 | |
| Средства | `fixed_assets` | Основни средства и ситен инвентар | |
| Плати | `payroll` | Вработени и плати | |
| Затворање | `closing` | Заклучување, годишна сметка, даночен биланс | |
| Поставки | `setup` | Параметри, даночни шифри, шеми за контирање | |
| | `audit` | Дневник на дејства | ✓ |

Запишувањето е посебен клуч `<клуч>.write`. `POST/PUT/PATCH/DELETE` бараат
`.write`; `GET` бара само клучот.
