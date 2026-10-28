<?php
/**
 * reconcile_money.php — hesabu ya pesa kwa SENTI (integer)
 * ------------------------------------------------------------------
 * Imetenganishwa kutoka reconcile.php ili iwezekane kuipima bila
 * database wala gateway.
 *
 * KWA NINI SIYO FLOAT: payment_transactions ina DECIMAL(10,2) na ada ya
 * 2.5% inazalisha senti halisi (TSh 1,050 -> net 1,023.75). Kujumlisha
 * maelfu ya float hupoteza senti, na ripoti ya kifedha inayotofautiana
 * kwa senti haiwezi kutetewa wakati wa idhini.
 *
 * Jumla zote za ripoti hufanyika kwa integer za senti, kisha
 * zinabadilishwa kuwa maandishi MARA MOJA mwishoni.
 * ------------------------------------------------------------------
 */

/** Badilisha thamani ya DECIMAL/float kuwa senti (integer). */
function senti($thamani): int
{
    return (int)round(((float)$thamani) * 100);
}

/** Badilisha senti kuwa maandishi ya DECIMAL(10,2) - yanafaa kwa SQL. */
function shil(int $senti): string
{
    return number_format($senti / 100, 2, '.', '');
}
