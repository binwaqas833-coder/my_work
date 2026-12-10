<?php
/**
 * payment_proof.php
 * ------------------------------------------------------------------
 * LANGO LA UTHIBITISHO: je, tunaruhusiwa kumkopesha mmiliki?
 *
 * Imetenganishwa kutoka payment_helper.php (2026-10-28) kwa sababu MOJA:
 * hii ni sehemu inayolinda pesa, hivyo LAZIMA iwezekane kuipima bila
 * database, bila router, na bila gateway. payment_helper.php inahitaji
 * vyote vitatu; faili hili halihitaji chochote.
 *
 * ── KWA NINI LANGO LINAHITAJIKA ──
 * completeVoucherPayment() huweka 'completed', na salio la reseller
 * linakokotolewa kutoka hapo (balance_helper.php). Hivyo kuandika
 * 'completed' = KUTENGENEZA PESA inayoweza kutolewa.
 *
 * Hapo awali function hiyo iliAMINI mwitaji: "webhook, poll au cron
 * amethibitisha na gateway kabla ya kunita". Dhana hiyo haikuwa
 * ikilazimishwa na kitu chochote. 2026-10-28 retryPaymentTransaction()
 * ilikuwa mwitaji ambaye HAKUTHIBITISHA, na resellers wakajitengenezea
 * salio kutoka miamala ya wateja WASIOLIPA.
 *
 * Sasa uthibitisho ni HOJA YA LAZIMA, na hapa ndipo inakaguliwa.
 * ------------------------------------------------------------------
 */

const UTHIBITISHO_WEBHOOK = 'webhook'; // webhook ya saini halali imesema success
const UTHIBITISHO_POLL    = 'poll';    // tumeuliza gateway SASA HIVI: success
const UTHIBITISHO_DENI    = 'deni';    // rekodi ni 'paid_pending_voucher' - pesa ilikwisha thibitishwa
const UTHIBITISHO_MOCK    = 'mock';    // development pekee (PAYMENT_MOCK_MODE)

/**
 * @param array  $txn         rekodi ya payment_transactions (inahitaji
 *                            'status' na 'gateway_reference')
 * @param string $uthibitisho UTHIBITISHO_*
 * @return string '' ikiwa inaruhusiwa, au SABABU ya kukataa.
 *
 * HAKUNA "default: ruhusu". Kila kisichoeleweka kinakataliwa.
 */
function kwaniniHatuwezikukopesha(array $txn, string $uthibitisho): string
{
    $hali = (string)($txn['status'] ?? '');

    switch ($uthibitisho) {

        case UTHIBITISHO_DENI:
            // Pesa ilithibitishwa zamani na ikahifadhiwa kama deni. Ndiyo
            // hali ambayo cron ya vocha inaikuta. HAIRUHUSIWI kwa hali
            // nyingine - vinginevyo ingekuwa njia ya kupita lango: mtu
            // angeita completeVoucherPayment(..., 'deni') kwa muamala
            // 'failed' na kujitengenezea pesa.
            return $hali === 'paid_pending_voucher'
                ? ''
                : "uthibitisho 'deni' unahitaji hali 'paid_pending_voucher', ilikuwa '{$hali}'";

        case UTHIBITISHO_WEBHOOK:
        case UTHIBITISHO_POLL:
            // Mwitaji amethibitisha na gateway (saini ya webhook, au
            // snippePaymentStatus() sasa hivi). Rekodi isiyo na reference
            // ya gateway haiwezi kuwa imethibitishwa na mtu YEYOTE -
            // hakuna kitu cha kuuliza gateway kuhusu.
            return !empty($txn['gateway_reference'])
                ? ''
                : "uthibitisho '{$uthibitisho}' hauwezekani: muamala hauna gateway_reference";

        case UTHIBITISHO_MOCK:
            // FAIL CLOSED: PAYMENT_MOCK_MODE isipokuwepo kabisa,
            // tunakataa. Production haipaswi kuwa na njia hii.
            return (defined('PAYMENT_MOCK_MODE') && PAYMENT_MOCK_MODE)
                ? ''
                : "uthibitisho 'mock' hauruhusiwi nje ya PAYMENT_MOCK_MODE";
    }

    return "uthibitisho haujulikani: '{$uthibitisho}'";
}
