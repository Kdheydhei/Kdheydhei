<?php
/* Extract from kristyhann.fr, a live online shop. Shared with the owner's agreement.
   Comments translated into English and the data file renamed. The code is otherwise unchanged. */

/* Amount still available on a gift card. */
function solde_cadeau($c) {
    return isset($c['solde']) ? (float)$c['solde'] : (float)($c['valeur'] ?? 0);
}

/* ============================================================
   Full cart calculation, in whole cents.
   SAME CALCULATION in the browser: the total shown is exactly
   the total paid.
   $lignes : [['prixC' => unit price in cents, 'qte' => n, 'envoi' => colis|courrier|cadeau], …]
             (colis = parcel, courrier = letter, cadeau = gift card sent by e-mail)
   $code   : null, or ['type' => promo|cadeau|fidelite, 'mode' => …, 'valeur' => … (balance for a card)]
   ============================================================ */
function calculer_totaux($lignes, $code, $destination, $reglages) {
    $portFr    = (int)round((float)($reglages['port'] ?? 4.99) * 100);
    $portMonde = (int)round((float)($reglages['portMonde'] ?? 10) * 100);
    $offertC   = (int)round((float)($reglages['portOffert'] ?? 49) * 100);
    $estCarte  = $code && ($code['type'] ?? '') === 'cadeau';

    // What the discount applies to: the whole cart for a gift card, only the products for a promo code
    $stC = 0; $baseC = 0;
    foreach ($lignes as $l) {
        $m = $l['prixC'] * $l['qte'];
        $stC += $m;
        if ($code && ($estCarte || $l['envoi'] !== 'cadeau')) $baseC += $m;
    }
    $redC = 0;
    if ($code && $baseC > 0) {
        $redC = (($code['mode'] ?? 'pourcentage') === 'pourcentage')
            ? (int)round($baseC * (float)$code['valeur'] / 100)
            : (int)round((float)$code['valeur'] * 100);
        $redC = min(max(0, $redC), $baseC);
    }

    // Discount spread over each item concerned (Stripe refuses negative lines)
    $unitaires = []; $articlesC = 0; $seuilC = 0; $colis = false; $courrier = false;
    foreach ($lignes as $k => $l) {
        $concerne = $code && ($estCarte || $l['envoi'] !== 'cadeau');
        $u = ($concerne && $baseC > 0) ? $l['prixC'] - (int)round($l['prixC'] * $redC / $baseC) : $l['prixC'];
        $unitaires[$k] = $u;
        $articlesC += $u * $l['qte'];
        if ($l['envoi'] !== 'cadeau') $seuilC += $u * $l['qte'];   // a gift card bought does not count towards free shipping
        if ($l['envoi'] === 'colis') $colis = true;
        if ($l['envoi'] === 'courrier') $courrier = true;
    }
    $redArticlesC = $stC - $articlesC;

    /* Shipping: only if there is at least one parcel. Free in France when the
       products, AFTER promo code or gift card, reach the threshold. */
    if (!$colis)                     $portC = 0;
    elseif ($destination === 'monde') $portC = $portMonde;
    elseif ($seuilC >= $offertC)      $portC = 0;
    else                              $portC = $portFr;

    // What is left on the gift card pays for delivery
    $couvertC = 0; $arrondiC = 0;
    if ($estCarte) $couvertC = min(max(0, (int)round((float)$code['valeur'] * 100) - $redArticlesC), $portC);
    $totalC = $articlesC + $portC - $couvertC;
    // Less than €0.50 left to pay after the card: too little for an online payment, so it is free
    if ($estCarte && $totalC > 0 && $totalC < 50) { $arrondiC = $totalC; $totalC = 0; }

    return [
        'stC' => $stC, 'unitaires' => $unitaires, 'articlesC' => $articlesC, 'redArticlesC' => $redArticlesC,
        'portC' => $portC, 'couvertC' => $couvertC, 'arrondiC' => $arrondiC, 'totalC' => $totalC,
        'reductionC' => $redArticlesC + $couvertC + $arrondiC,
        'carteUtiliseeC' => $estCarte ? $redArticlesC + $couvertC : 0,
        'colis' => $colis, 'courrier' => $courrier,
        'manqueC' => ($colis && $destination !== 'monde' && $portC > 0) ? max(0, $offertC - $seuilC) : 0,
    ];
}

/* Order paid entirely by gift card: the amount is taken off the balance
   UNDER LOCK, after checking it is still available (two orders placed at
   the same time with the same card cannot empty it twice).
   kh_modifier() locks the file, reads it again, applies the change, then
   writes a temporary file and renames it. */
function reserver_carte($codeSaisi, $montant) {
    $codeSaisi = strtoupper(trim((string)$codeSaisi));
    return (bool)kh_modifier('cards.json', function (&$codes) use ($codeSaisi, $montant) {
        foreach ($codes as $k => $c) {
            if (strtoupper($c['code'] ?? '') !== $codeSaisi || ($c['type'] ?? '') !== 'cadeau') continue;
            if (empty($c['actif']) || solde_cadeau($c) < round((float)$montant, 2) - 0.02) return false;
            $solde = round(max(0, solde_cadeau($c) - (float)$montant), 2);
            $codes[$k]['solde'] = $solde;
            $codes[$k]['utilise'] = (int)($c['utilise'] ?? 0) + 1;
            $codes[$k]['dernier_usage'] = date('c');
            if ($solde <= 0) $codes[$k]['actif'] = false;
            return true;
        }
        return false;
    });
}
