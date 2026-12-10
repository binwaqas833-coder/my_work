<?php
/**
 * tests/test_payment_proof.php
 * ------------------------------------------------------------------
 * Jaribio la LANGO LA UTHIBITISHO - sehemu iliyoshindikana 2026-10-28.
 *
 * Kila jaribio hapa linajibu swali moja: "je, njia hii inaweza
 * kutengeneza pesa isiyokuwepo?" Jibu LAZIMA liwe hapana.
 * ------------------------------------------------------------------
 */

// Production: mock IMEZIMWA. Hii ndiyo hali tunayoilinda.
if (!defined('PAYMENT_MOCK_MODE')) {
    define('PAYMENT_MOCK_MODE', false);
}
require_once __DIR__ . '/../payment_proof.php';

/** Rekodi ya mfano. */
function txn(string $hali, ?string $ref = 'SN1793000000000000000'): array
{
    return ['status' => $hali, 'gateway_reference' => $ref];
}

$inaruhusiwa = static fn(array $t, string $u): bool => kwaniniHatuwezikukopesha($t, $u) === '';

kikundi('LANGO: malipo yasiyofanikiwa HAYAWEZI kukopeshwa');

// Hii ndiyo exploit HALISI ya 2026-10-28: muamala 'failed' (mteja
// hakulipa) uligeuzwa kuwa salio. Kila njia ya kuufikia lango nayo
// LAZIMA ikatae.
foreach (['failed', 'pending', 'duplicate', 'expired', '', 'completed'] as $hali) {
    thibitisha(!$inaruhusiwa(txn($hali), UTHIBITISHO_DENI),
        "hali '{$hali}' + uthibitisho 'deni' imekataliwa");
}

thibitisha($inaruhusiwa(txn('paid_pending_voucher'), UTHIBITISHO_DENI),
    "hali 'paid_pending_voucher' + 'deni' inaruhusiwa (pesa ilikwisha thibitishwa)");

kikundi('LANGO: uthibitisho usiojulikana unakataliwa (hakuna "default: ruhusu")');

foreach (['', 'admin', 'yes', 'true', '1', 'verified', 'manual', 'Kukamilisha',
          'WEBHOOK', 'Poll', 'force'] as $bandia) {
    thibitisha(!$inaruhusiwa(txn('pending'), $bandia),
        "uthibitisho bandia '{$bandia}' umekataliwa");
}

kikundi('LANGO: webhook/poll zinahitaji gateway_reference');

foreach ([UTHIBITISHO_WEBHOOK, UTHIBITISHO_POLL] as $u) {
    thibitisha(!$inaruhusiwa(txn('pending', null), $u),
        "'{$u}' bila gateway_reference imekataliwa");
    thibitisha(!$inaruhusiwa(txn('pending', ''), $u),
        "'{$u}' na gateway_reference tupu imekataliwa");
    thibitisha($inaruhusiwa(txn('pending'), $u),
        "'{$u}' na gateway_reference halali inaruhusiwa");
}

kikundi('LANGO: mock HAIFANYI KAZI production');

// PAYMENT_MOCK_MODE = false hapo juu. Kama hii ingepita, mtu yeyote
// anayeweza kuita completeVoucherPayment(..., 'mock') angetengeneza pesa.
thibitisha(!$inaruhusiwa(txn('pending'), UTHIBITISHO_MOCK),
    "'mock' imekataliwa wakati PAYMENT_MOCK_MODE = false");

kikundi('LANGO: sababu ya kukataa inaelezwa (kwa error_logs)');

$sababu = kwaniniHatuwezikukopesha(txn('failed'), UTHIBITISHO_DENI);
thibitisha($sababu !== '' && str_contains($sababu, 'failed'),
    'kukataa kunarudisha sababu inayoeleweka, siyo bool tupu');
