-- =====================================================================
-- 2026-12-11_timezone_eat_shift.sql
-- Kulinda muda ambao wateja WAMELIPIA, wakati saa zinapohama UTC -> EAT
-- ---------------------------------------------------------------------
-- Seva ilikuwa UTC kabisa (OS, PHP na MySQL). Dar es Salaam ni UTC+3.
-- config.php sasa inaweka PHP 'Africa/Dar_es_Salaam' na MySQL '+03:00'.
--
-- TATIZO: safu za DATETIME ni "naive" - MySQL huhifadhi herufi zilezile
-- bila kujua timezone. Vocha yenye expiry_date '2026-12-12 10:00'
-- iliandikwa ikimaanisha 10:00 UTC = 13:00 EAT. NOW() ikihamia EAT,
-- ulinganisho `expiry_date < NOW()` ungeiondoa saa 10:00 EAT - yaani
-- SAA TATU MAPEMA kuliko mteja alivyolipia.
--
-- SAFU ZA TIMESTAMP HAZIGUSWI: MySQL huzihifadhi kama UTC ndani na
-- kuzigeuza kwa session time_zone wakati wa kusoma. Zitajirekebisha
-- zenyewe mara tu session ikiwa '+03:00'. Kuzihamisha kungezifanya
-- kuwa mbele kwa saa 3 - kosa la pili juu ya la kwanza.
-- (vouchers.created_at ni TIMESTAMP. vouchers.expiry_date ni DATETIME.)
--
-- ZA NYUMA HAZIGUSWI: safu iliyokwisha pita ikiongezwa saa 3 ingeweza
-- KUFUFUKA - vocha iliyoisha dakika 10 zilizopita ingekuwa hai tena kwa
-- saa 2:50. Tunahamisha za BAADAYE pekee. Za nyuma zimekwisha isha kwa
-- hesabu yoyote ile, hivyo hazina madhara.
--
-- Hii inaweza kutenduliwa: badilisha INTERVAL 3 HOUR kuwa -3.
-- =====================================================================

-- ── MUHIMU: MPANGILIO WA KUKIMBIA ──
-- 1. Kimbiza SQL hii KWANZA, kabla ya kupeleka config.php mpya.
-- 2. Ndipo peleka kodi.
--
-- Sababu: expire_vouchers.php inakimbia KILA DAKIKA 5. Kodi ikitangulia,
-- cron ingeona vocha 18 zinazoisha ndani ya saa 3 kama "zimeisha" na
-- kuzifuta kwenye router kabla hatujazilinda.
--
-- Na session LAZIMA iwe UTC hapa chini: `expiry_date > NOW()` inalinganisha
-- thamani zilizohifadhiwa (UTC) na sasa. NOW() ikiwa tayari EAT, vocha
-- zinazoisha ndani ya saa 3 zijazo zingeonekana zimekwisha isha na
-- ZINGEACHWA NYUMA - ndizo hasa zinazohitaji ulinzi zaidi.
SET time_zone = '+00:00';

-- Rekodi ya kabla (kwa uthibitisho)
SELECT 'KABLA' AS hatua,
       (SELECT COUNT(*) FROM vouchers      WHERE expiry_date          > NOW()) AS vocha_hai,
       (SELECT COUNT(*) FROM subscriptions WHERE expires_at           > NOW()) AS sub_hai,
       (SELECT COUNT(*) FROM users         WHERE subscription_expires > NOW()) AS user_sub_hai,
       (SELECT COUNT(*) FROM ppp_customers WHERE paid_until           > NOW()) AS ppp_hai;

-- ── 1. Vocha zisizoisha bado ──
UPDATE vouchers
   SET expiry_date = DATE_ADD(expiry_date, INTERVAL 3 HOUR)
 WHERE expiry_date > NOW();

-- ── 2. Subscriptions za resellers ──
UPDATE subscriptions
   SET expires_at = DATE_ADD(expires_at, INTERVAL 3 HOUR)
 WHERE expires_at > NOW();

UPDATE subscriptions
   SET grace_until = DATE_ADD(grace_until, INTERVAL 3 HOUR)
 WHERE grace_until IS NOT NULL AND grace_until > NOW();

-- ── 3. Nakala ya subscription iliyohifadhiwa kwenye users ──
UPDATE users
   SET subscription_expires = DATE_ADD(subscription_expires, INTERVAL 3 HOUR)
 WHERE subscription_expires IS NOT NULL AND subscription_expires > NOW();

-- ── 4. PPPoE (tupu leo, lakini iwepo endapo itajazwa kabla ya kukimbia) ──
UPDATE ppp_customers
   SET paid_until = DATE_ADD(paid_until, INTERVAL 3 HOUR)
 WHERE paid_until IS NOT NULL AND paid_until > NOW();

-- ── 5. OTP na vizuizi vya muda mfupi: vinaisha dakika chache, lakini
--       vikiachwa vingeonekana vimeisha mara moja na mtumiaji
--       angelazimika kuomba OTP nyingine bila sababu. ──
UPDATE users
   SET otp_expires_at = DATE_ADD(otp_expires_at, INTERVAL 3 HOUR)
 WHERE otp_expires_at IS NOT NULL AND otp_expires_at > NOW();

UPDATE voucher_attempts
   SET blocked_until = DATE_ADD(blocked_until, INTERVAL 3 HOUR)
 WHERE blocked_until IS NOT NULL AND blocked_until > NOW();

-- Rekodi ya baada
SELECT 'BAADA' AS hatua,
       (SELECT COUNT(*) FROM vouchers      WHERE expiry_date          > NOW()) AS vocha_hai,
       (SELECT COUNT(*) FROM subscriptions WHERE expires_at           > NOW()) AS sub_hai,
       (SELECT COUNT(*) FROM users         WHERE subscription_expires > NOW()) AS user_sub_hai,
       (SELECT COUNT(*) FROM ppp_customers WHERE paid_until           > NOW()) AS ppp_hai;
