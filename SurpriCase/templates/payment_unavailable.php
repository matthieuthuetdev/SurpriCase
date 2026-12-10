<div class="row justify-content-center"><div class="col-xl-9">
  <div class="mb-4"><p class="eyebrow">Récapitulatif de votre commande</p><h1 class="h2 mb-1">Vérifiez votre commande avant le paiement</h1><p class="text-secondary mb-0">Commande <?= $e($order['order_reference']) ?></p></div>
  <?php if (!empty($paymentError)): ?><div class="alert alert-danger"><?= $e($paymentError) ?></div><?php endif ?>
  <?php if (!empty($betaAccessBlocked)): ?><div class="alert alert-info">Les paiements de test sont réservés aux bêta-testeurs invités par SurpriCase.</div><?php endif ?>
  <?php if (!empty($_GET['annule'])): ?><div class="alert alert-info">Le paiement a été annulé. La commande reste disponible et vous pouvez réessayer.</div><?php endif ?>
  <?php if (!empty($otherUnpaidOrderCount) && !empty($paymentsConfigured) && empty($betaAccessBlocked)): ?>
<div class="alert alert-info d-flex flex-wrap justify-content-between align-items-center gap-3" role="note"><div><strong>Vous avez d’autres commandes en attente ?</strong><div>Regroupez-les pour les régler en une seule fois, en un seul paiement.</div></div><a class="btn btn-outline-love" href="<?= $e($url('/commandes/regler-solde')) ?>">Régler toutes mes commandes</a></div>
<?php endif ?><section class="form-card mb-4"><h2 class="h5">Offres sélectionnées</h2><div class="payment-order-summary">
    <?php foreach ($summaryItems as $item): ?><div class="d-flex justify-content-between gap-3 py-2 border-bottom"><span><?= $e($item['description']) ?> · <?= (int) $item['quantity'] ?> calendrier(s)</span><strong><?= number_format(((int) $item['total_cents']) / 100, 2, ',', ' ') ?> €</strong></div><?php endforeach ?>
    <?php if (!empty($promoQuote)): ?><div class="d-flex justify-content-between gap-3 py-2 border-bottom text-success"><span>Code <?= $e($promoQuote['code']) ?> (<?= (int) $promoQuote['discount_percent'] ?> %)</span><strong>&minus;<?= number_format(((int) $promoQuote['discount_cents']) / 100, 2, ',', ' ') ?>&nbsp;&euro;</strong></div><?php endif ?>
    <div class="d-flex justify-content-between gap-3 pt-3"><strong>Total &agrave; payer</strong><strong><?= number_format(((int) ($discountedTotalCents ?? $order['total_cents'])) / 100, 2, ',', ' ') ?>&nbsp;&euro;</strong></div>
  </div></section>
  <form class="form-card" method="post" action="<?= $e($url('/commandes/'.(int) $order['id'].'/paiement')) ?>">
    <input type="hidden" name="_token" value="<?= $e($token) ?>">
    <h2 class="h5">Informations de facturation</h2><p class="text-secondary">Vérifiez ces informations avant de poursuivre vers Stripe. Elles serviront à préparer votre facture.</p>
    <div class="row g-3">
      <div class="col-md-6"><label class="form-label">Nom</label><input class="form-control" value="<?= $e($order['buyer_first_name'].' '.$order['buyer_last_name']) ?>" readonly></div>
      <div class="col-md-6"><label class="form-label">Adresse e-mail</label><input class="form-control" value="<?= $e($order['buyer_email']) ?>" readonly></div>
      <div class="col-12"><label class="form-label" for="buyer-type">Type de facturation</label><select class="form-select" id="buyer-type" name="buyer_type"><option value="individual" <?= ($billing['buyer_type'] ?? 'individual') === 'individual' ? 'selected' : '' ?>>Particulier</option><option value="company" <?= ($billing['buyer_type'] ?? '') === 'company' ? 'selected' : '' ?>>Entreprise</option></select></div>
      <div class="col-md-6" data-company-field><label class="form-label" for="buyer-company">Nom de l’entreprise</label><input class="form-control" id="buyer-company" name="buyer_company_name" maxlength="190" value="<?= $e($billing['buyer_company_name'] ?? '') ?>"></div>
      <div class="col-md-3" data-company-field><label class="form-label" for="buyer-siren">SIREN</label><input class="form-control" id="buyer-siren" name="buyer_siren" maxlength="9" value="<?= $e($billing['buyer_siren'] ?? '') ?>"></div>
      <div class="col-md-3" data-company-field><label class="form-label" for="buyer-vat">N° de TVA</label><input class="form-control" id="buyer-vat" name="buyer_vat_number" maxlength="32" value="<?= $e($billing['buyer_vat_number'] ?? '') ?>"></div>
      <div class="col-md-6"><label class="form-label" for="buyer-phone">Téléphone</label><input class="form-control" id="buyer-phone" name="buyer_phone" type="tel" maxlength="40" value="<?= $e($billing['buyer_phone'] ?? '') ?>"></div>
      <div class="col-md-6"><label class="form-label" for="buyer-country">Pays (code à deux lettres)</label><input class="form-control text-uppercase" id="buyer-country" name="buyer_country_code" maxlength="2" pattern="[A-Za-z]{2}" required value="<?= $e($billing['buyer_country_code'] ?? 'FR') ?>"></div>
      <div class="col-12"><label class="form-label" for="buyer-address">Adresse</label><input class="form-control" id="buyer-address" name="buyer_address_line1" maxlength="255" required value="<?= $e($billing['buyer_address_line1'] ?? '') ?>"></div>
      <div class="col-12"><label class="form-label" for="buyer-address2">Complément d’adresse (facultatif)</label><input class="form-control" id="buyer-address2" name="buyer_address_line2" maxlength="255" value="<?= $e($billing['buyer_address_line2'] ?? '') ?>"></div>
      <div class="col-md-4"><label class="form-label" for="buyer-postal">Code postal</label><input class="form-control" id="buyer-postal" name="buyer_postal_code" maxlength="32" required value="<?= $e($billing['buyer_postal_code'] ?? '') ?>"></div>
      <div class="col-md-5"><label class="form-label" for="buyer-city">Ville</label><input class="form-control" id="buyer-city" name="buyer_city" maxlength="120" required value="<?= $e($billing['buyer_city'] ?? '') ?>"></div>
      <div class="col-md-3"><label class="form-label" for="buyer-region">Région / département</label><input class="form-control" id="buyer-region" name="buyer_region" maxlength="120" value="<?= $e($billing['buyer_region'] ?? '') ?>"></div>
    </div>
    <div class="alert alert-light border mt-4 mb-0">
      <?php if (($paymentMode ?? 'test') === 'test'): ?><strong>Environnement de test :</strong> aucun argent réel ne sera prélevé et aucune facture commerciale ne sera émise pour un paiement fictif. Lorsque les paiements réels seront ouverts, la facture sera envoyée par e-mail sous 24 à 48 h après confirmation du paiement.
      <?php else: ?><strong>Paiement réel :</strong> en validant, vous serez redirigé vers Stripe pour régler le montant affiché. Après confirmation du paiement, votre facture vous sera envoyée par e-mail sous 24 à 48 h.<?php endif ?>
    </div>
    <div class="mt-4 p-3 rounded border bg-light"><label class="form-label" for="promotion-code">Code promotionnel</label><div class="input-group"><input class="form-control" id="promotion-code" name="promotion_code" type="text" maxlength="60" autocomplete="off" value="<?= $e($promoCode ?? '') ?>" placeholder="Saisissez votre code promotionnel"><button class="btn btn-outline-love" type="submit" name="action" value="apply_promo" formnovalidate>Appliquer</button></div><div class="form-text">La r&eacute;duction est calcul&eacute;e par SurpriCase et affich&eacute;e ici avant le paiement.</div><?php if (!empty($promoQuote)): ?><div class="small text-success mt-2">Code appliqu&eacute; : <?= $e($promoQuote['applies_to'] === 'cheapest_calendar' ? 'remise sur le calendrier le moins cher' : 'remise sur toute la commande') ?>.</div><?php endif ?></div>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mt-4"><a class="btn btn-outline-love" href="<?= $e($url('/tableau-de-bord')) ?>">Revenir à mes calendriers</a>
      <?php if (!empty($promoFree)): ?><button class="btn btn-love btn-lg" type="submit" name="action" value="pay">Valider ma commande sans paiement</button><?php elseif (!empty($betaAccessBlocked)): ?><button class="btn btn-love btn-lg" type="button" disabled>Paiement réservé aux bêta-testeurs</button>
      <?php elseif (!empty($paymentsConfigured)): ?><button class="btn btn-love btn-lg" type="submit" name="action" value="pay">Valider et payer sur Stripe <?= ($paymentMode ?? 'test') === 'test' ? '(test)' : '' ?></button>
      <?php else: ?><button class="btn btn-love btn-lg" type="button" disabled>Paiement temporairement indisponible</button><?php endif ?>
    </div>
    <?php if (empty($paymentsConfigured) && empty($betaAccessBlocked)): ?><p class="small text-secondary mt-3 mb-0">Le paiement Stripe n’est pas encore configuré. Votre commande reste enregistrée et aucun débit ne sera effectué.</p><?php endif ?>
  </form>
</div></div>
<script>
(()=>{const type=document.querySelector('#buyer-type');const fields=document.querySelectorAll('[data-company-field]');const update=()=>fields.forEach(field=>{field.hidden=type.value!=='company';const input=field.querySelector('input');if(input)input.required=type.value==='company'&&input.id==='buyer-company';});type?.addEventListener('change',update);update();})();
</script>
