# Kuunganisha SMS — Kliqo

SMS za Tech5G zinapita Kliqo (`api.kliqo.klikcel.com`), lango la
Klikcel. Hati hii ni ya kuiweka kazi kwenye seva.

---

## ⚠️ KITU KIMOJA CHA KUJUA KABLA YA KILA KITU

**Saini ya webhook haijaandikwa kwenye docs ya Kliqo.**

Docs yao inaagiza, kwa maneno yao:

> "Every delivery is signed and carries an event id and a timestamp.
> Verify the signature before acting..."

…lakini **hawataji jina la header wala algorithm popote.** Nilitafuta
bundle yote ya docs yao: hakuna `hmac`, `signing`, `whsec`, `sha256=`,
`X-Kliqo-Signature`. Maneno matatu ya `kliqo-` yaliyopo ni njia ya logo
na ufunguo wa theme.

Pia: **hakuna API ya kusajili webhook.** Docs: *"Endpoints are managed
from the console — there is no API for registering one yet."*

### Matokeo yake kwenye mfumo huu

| | Hali |
|---|---|
| Kutuma SMS | **INAFANYA KAZI** — imejaribiwa kwa namba halisi tatu |
| Kujua hali ya SMS | **INAFANYA KAZI** kwa `sms_reconcile.php` (poll) |
| Webhook | **INAPOKEA lakini HAITENDI** mpaka saini ijulikane |

`kliqo_webhook.php` imeandikwa **fail-closed**: bila saini
inayothibitishwa, haitendi chochote — LAKINI inaandika header zote
zilizofika kwenye `error_logs`. **Tukio moja halisi linatosha kutufichua
muundo.** Ona §4.

Hivyo `sms_reconcile.php` **siyo ziada** — ndiyo njia inayofanya kazi
leo. Isipokimbia, kila SMS inakaa `sent` milele.

---

## 1. VPS — weka siri

Siri **haziingii kwenye git**. Zinaingia sehemu mbili:

```bash
# (a) secrets.env — crons zinaisoma
sudo tee -a /var/www/tech5g/private/secrets.env >/dev/null <<'EOF'
KLIQO_API_KEY=klq_live_XXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXX
KLIQO_SENDER=TECH5G WIFI
EOF
sudo chmod 600 /var/www/tech5g/private/secrets.env
sudo chown tech5g:tech5g /var/www/tech5g/private/secrets.env
```

```bash
# (b) FPM pool — ukurasa wa webhook unaisoma
sudo nano /etc/php/8.3/fpm/pool.d/tech5g.conf
```

Ongeza:

```ini
env[KLIQO_API_KEY] = "klq_live_XXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXX"
env[KLIQO_SENDER]  = "TECH5G WIFI"
```

```bash
sudo systemctl reload php8.3-fpm
```

> **Kumbuka:** `php-fpm.conf` ya Webuzo HAIPO kwenye seva hii.
> `systemctl reload php8.3-fpm` ndiyo amri sahihi.

### Kwa PC yako (development)

`secrets.local.php` (iko kwenye `.gitignore` kwa `*.local.php`):

```php
return [
    'KLIQO_API_KEY' => 'klq_live_...',
];
```

**⚠️ HAKUNA MOCK MODE KWA SMS.** Tofauti na malipo (ambapo
`PAYMENT_MOCK_MODE` inatoa vocha bila pesa), key ikiwepo **SMS
INAENDA** na pochi inakatwa. Toa maoni kwenye mstari huo kama hutaki
kutuma SMS halisi kutoka PC.

---

## 2. Database

```bash
mysql -u root -p login_signup < migrations/2026-12-09_kliqo_sms.sql
```

Jedwali mbili:

- **`sms_messages`** — rekodi ya kila SMS. `reference` ina **UNIQUE
  KEY**, na hiyo ndiyo kinga ya kutuma mara mbili (ona §5).
- **`sms_webhook_events`** — `event_id` ni PRIMARY KEY, ku-dedupe
  matukio ya at-least-once.

Kagua:

```sql
SHOW TABLES LIKE 'sms%';
SHOW INDEX FROM sms_messages WHERE Key_name = 'uq_sms_reference';
```

Ya pili **LAZIMA** irudishe safu. Bila UNIQUE key hiyo, cron
inayokimbia kila dakika 5 inatuma SMS **288 kwa siku kwa mteja mmoja**.

---

## 3. Crons

```cron
# Kukata muda + SMS za onyo (awamu tatu)
*/5 * * * * cd /var/www/tech5g/app && set -a && . /var/www/tech5g/private/secrets.env && set +a && /usr/bin/php ppp_expire.php >> /var/log/tech5g-ppp.log 2>&1

# Kuuliza Kliqo hali HALISI ya SMS (bila hii, kila SMS inakaa 'sent')
*/10 * * * * cd /var/www/tech5g/app && set -a && . /var/www/tech5g/private/secrets.env && set +a && /usr/bin/php sms_reconcile.php >> /var/log/tech5g-sms.log 2>&1
```

Tengeneza log **kabla**, ikiwa ya `tech5g`, vinginevyo cron inatuma
barua na kuanzisha mzunguko wa bounce:

```bash
sudo touch /var/log/tech5g-sms.log
sudo chown tech5g:tech5g /var/log/tech5g-sms.log
```

> `set -a; . secrets.env; set +a` ni **LAZIMA**. `php sms_reconcile.php`
> pekee hutumia `secrets.local.php` yenye funguo yaliyokufa, na
> utaona makosa yasiyokuwepo.

---

## 4. Webhook — kufichua saini

### (a) Sajili URL kwenye console ya Kliqo

```
https://tech5g.co.tz/kliqo_webhook.php
```

Matukio: `sms.sent`, `sms.delivered`, `sms.failed`.

URL **lazima iwe HTTPS** na ifikike kutoka intaneti. Docs: anwani za
ndani zinakataliwa wakati wa kusajili **na tena wakati wa kuleta
tukio** (kuzuia DNS rebinding).

### (b) Subiri tukio moja, kisha soma header

Tukio la kwanza linaandika header zote kwenye `error_logs`:

```sql
SELECT created_at, context
  FROM error_logs
 WHERE source = 'kliqo_webhook.php'
 ORDER BY id DESC LIMIT 1;
```

Tafuta kwenye `headers`:

- Jina lenye `SIGNATURE` au `SIGN` → hiyo ni `KLIQO_WEBHOOK_SIG_HEADER`
- Jina lenye `TIMESTAMP` au `TS` → hiyo ni `KLIQO_WEBHOOK_TS_HEADER`
- **Urefu wa thamani** unasema algorithm:
  - herufi 64 za hex → HMAC-SHA256 hex
  - herufi 44 zinazoishia `=` → HMAC-SHA256 base64
  - herufi 40 za hex → SHA1 (ni ya zamani, lakini ipo)

### (c) Washa

```ini
env[KLIQO_WEBHOOK_SECRET]     = "<siri kutoka console>"
env[KLIQO_WEBHOOK_SIG_HEADER] = "HTTP_X_KLIQO_SIGNATURE"
env[KLIQO_WEBHOOK_TS_HEADER]  = "HTTP_X_KLIQO_TIMESTAMP"
env[KLIQO_WEBHOOK_SIG_SCHEME] = "ts.body"
```

`KLIQO_WEBHOOK_SIG_SCHEME`: `ts.body` | `body` | `ts.body.b64` | `body.b64`

```bash
sudo systemctl reload php8.3-fpm
```

Thibitisha `KLIQO_WEBHOOK_READY` ni kweli, kisha tukio lijalo
**linatendwa** na saini mbaya **inakataliwa 401**.

### Kwa nini tunajibu 200 tusipoweza kuthibitisha

Docs: *"An endpoint that keeps failing is disabled, and you are told."*
Kama tungejibu 401 kwa kila tukio wakati hatujui saini, Kliqo
wangeizima endpoint — na tungepoteza **njia yenyewe** ya kujifunza
muundo.

Hii inakubalika **hapa pekee** kwa sababu matukio haya ni **taarifa**:
kupoteza tukio hakughalimu pesa, hakumnyimi mteja intaneti, hakutoi
vocha. Kwa webhook ya **malipo** jibu lingekuwa 500. Tofauti hiyo
ndiyo inayofanya 200 kuwa sahihi hapa na kuwa kosa kubwa huko.

---

## 5. Kinga ya kutuma mara mbili

Mfumo **mmoja** unalinda njia zote: `reference` yenye UNIQUE KEY.
Rekodi inaandikwa **KABLA** ya kutuma, hivyo INSERT ya pili inagonga
duplicate key bila kugusa mtandao. Ni atomic — cron mbili zinazokimbia
pamoja haziwezi kutuma mbili.

| Ujumbe | Reference | Inatumwa |
|---|---|---|
| Onyo la kuisha | `SMS-PPPONYO-{id}-{YYYYMMDD}` | mara **moja kwa siku** kwa mteja |
| Muda umeisha | `SMS-PPPCUT-{id}-{YYYYMMDD}` | mara **moja kwa siku** kwa mteja |
| Malipo | `SMS-PPPPAY-{payment_id}` | mara **moja kabisa** kwa malipo |

Reference ya malipo **haina tarehe** kwa makusudi: webhook ya Snippe
inajaribu tena mara 5, na `payment_id` ni ya mara moja kabisa.

Reference ile ile inatumwa **pia** kama `Idempotency-Key` kwa Kliqo —
hivyo kuna safu mbili: yetu (DB) na yao.

---

## 6. Thibitisha

```bash
cd /var/www/tech5g/app
set -a; . /var/www/tech5g/private/secrets.env; set +a

# (a) Key inafanya kazi? (haitumi SMS)
php tools/sms_send.php --me

# (b) Tuma SMS ya jaribio
php tools/sms_send.php 0712345678

# (c) Hali yake
php tools/sms_send.php --hali SMS-TEST-0712345678-20261209120000

# (d) Reconcile
php sms_reconcile.php
```

### Kinachotarajiwa

`--me` inarudisha HTTP 200, `environment: "live"`, biashara
`Tech 5G WiFi`, na scopes zikiwemo `sms.send` + `sms.view`.

Kutuma kunarudisha HTTP **202** (Accepted), `status: queued`,
`encoding: "gsm7"`, `sandbox: false`.

`sms_reconcile.php` inapandisha `sent` → `delivered`.

### Hali za `sms_messages`

| Hali | Maana |
|---|---|
| `pending` | rekodi ipo, hali HAIJULIKANI (ombi lilikatika) |
| `sent` | Kliqo wamekubali; simu haijathibitisha |
| `delivered` | simu imethibitisha |
| `failed` | imekataliwa au haikufika |
| `skipped` | lango lilizimwa; **hakuna ombi lililotumwa** |

`outcome = no_report` inamaanisha imetumwa lakini mtandao haukuthibitisha
kwa saa 48. **SIYO `failed`** — inaweza kuwa imefika.

---

## 7. Bei — na kwa nini 402 ni jibu la kawaida

Key yetu **haina** `wallet.view` wala `usage.view`, na
`POST /v1/sms/quote` inarudisha **404**
(*"This endpoint isn't available for business API keys"*).
Zote mbili zimejaribiwa.

Hivyo:

> **HATUWEZI kujua salio kabla ya kutuma, na HATUWEZI kuuliza bei.**

Salio lililoisha linajulikana **TU** wakati wa kutuma, kwa HTTP **402**
yenye `required_tzs`. Hiyo siyo bug — ni muundo wa key tulionao.

`ppp_expire.php` na `sms_reconcile.php` zinaandika kwenye `error_logs`
pale SMS zote zinashindikana na hakuna iliyofanikiwa — hiyo ndiyo dalili
pekee ya salio lililoisha tuliyo nayo.

**Kuomba scope ya `wallet.view`** kwenye console kungetuwezesha
kuangalia salio mapema na kuonya kabla ya kukwama. Inapendekezwa.

### Herufi na bei

Sehemu moja = herufi **160** (GSM-7) au **70** (UCS-2). **Kila sehemu
inalipiwa.**

Alama **moja** isiyo ya GSM-7 — emoji, au `—` badala ya `-` —
inapunguza ujumbe kutoka 160 hadi 70. **SMS moja inakuwa tatu.**

Ndiyo maana template zote ni ASCII, na
`tests/test_kliqo_sms.php` inakagua **kila moja**: ni GSM-7, na ni
sehemu **moja**.

> Emoji ni **kipande mbili** cha UTF-16. `mb_strlen` inasema 1 lakini
> mtandao unahesabu 2 — hivyo `kliqoSegments()` inahesabu UTF-16, siyo
> herufi. Herufi 69 + emoji = vipande 71 = **SMS mbili**.

---

## 8. Faili

| Faili | Kazi |
|---|---|
| `kliqo_client.php` | mtandao pekee; **haigusi DB**, haitupi exception |
| `sms_helper.php` | DB + template + kuunganisha na PPPoE |
| `kliqo_webhook.php` | endpoint ya matukio (fail-closed) |
| `sms_reconcile.php` | CRON — kuuliza hali halisi |
| `tools/sms_send.php` | CLI ya kutuma/kukagua kwa mkono |
| `migrations/2026-12-09_kliqo_sms.sql` | jedwali mbili |
| `tests/test_kliqo_sms.php` | majaribio |

### Kanuni inayotawala zote

> **SMS HAIPASWI KAMWE KUVUNJA KITU KINGINE.**

`smsTuma()` **haitupi exception kamwe** — kila kitu kimezungushwa
try/catch na jibu ni array. Mlaji wake mmoja ni `pppCompletePayment()`,
njia ya **PESA**: exception hapo ingefanya `snippe_webhook.php` ajibu
500, na Snippe wajaribu tena **malipo yaliyokwisha kufanikiwa**.

Hivyo mteja amelipa, muda umeongezwa, router imewashwa — kisha SMS
ikashindikana. Matokeo ni rekodi ya `failed` kwenye `sms_messages`,
siyo ukurasa mweupe.
