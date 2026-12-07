<section class="form-card mx-auto" style="max-width:760px">
  <p class="eyebrow">SurpriCase · Programme bêta</p>
  <?php if (($decision ?? '') === 'accepted' || ($invitation['status'] ?? '') === 'accepted'): ?>
    <h1 class="h2">Merci, votre invitation est acceptée</h1><p class="text-secondary">L’accès aux paiements de test est maintenant activé pour votre compte. Vous recevrez par e-mail les parcours à essayer et le lien du questionnaire.</p>
  <?php elseif (($decision ?? '') === 'declined' || ($invitation['status'] ?? '') === 'declined'): ?>
    <h1 class="h2">Invitation refusée</h1><p class="text-secondary">C’est noté. Vous n’avez rien d’autre à faire et aucun suivi de participation ne vous sera envoyé.</p>
  <?php else: ?>
    <h1 class="h2">Invitation à tester les paiements</h1><p>Bonjour <?= $e($invitation['first_name'] ?: 'bonjour') ?>,</p><p class="text-secondary">Les paiements sont fictifs et utilisent Stripe en mode test. Aucun argent réel ne sera prélevé. Votre participation ne commence qu’après votre choix.</p>
    <?php if (!empty($notice)): ?><div class="alert alert-info"><?= $e($notice) ?></div><?php endif ?>
    <div class="d-flex flex-wrap gap-2 mt-4">
      <?php if (in_array($decision ?? '', ['accept', 'decline'], true)): ?>
      <form method="post"><input type="hidden" name="_token" value="<?= $e($token) ?>"><input type="hidden" name="decision" value="<?= $e($decision) ?>"><button class="btn <?= $decision === 'accept' ? 'btn-love' : 'btn-outline-secondary' ?>" type="submit"><?= $decision === 'accept' ? 'Confirmer mon acceptation' : 'Confirmer mon refus' ?></button></form>
      <?php else: ?>
      <form method="post"><input type="hidden" name="_token" value="<?= $e($token) ?>"><input type="hidden" name="decision" value="accept"><button class="btn btn-love" type="submit">Accepter l’invitation</button></form>
      <form method="post"><input type="hidden" name="_token" value="<?= $e($token) ?>"><input type="hidden" name="decision" value="decline"><button class="btn btn-outline-secondary" type="submit">Refuser</button></form>
      <?php endif ?>
    </div>
    <p class="small text-secondary mt-4 mb-0">Si vous refusez, ne donnez pas suite au courriel d’invitation. Aucun autre message de participation ne vous sera envoyé.</p>
  <?php endif ?>
</section>
