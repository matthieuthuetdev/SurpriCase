<section class="form-card mx-auto" style="max-width:820px">
  <p class="eyebrow">SurpriCase · Retour bêta</p><h1 class="h2">Questionnaire sur le paiement</h1>
  <?php if (!empty($submitted)): ?><div class="alert alert-success">Merci ! Votre réponse a été enregistrée. Une synthèse sera préparée lorsque toutes les personnes ayant accepté auront répondu.</div>
  <?php else: ?>
    <p class="text-secondary">Vos réponses aideront à repérer les étapes à clarifier et les erreurs à corriger. Elles seront utilisées pour produire une synthèse du test.</p>
    <?php if (!empty($error)): ?><div class="alert alert-warning"><?= $e($error) ?></div><?php endif ?>
    <form method="post" class="mt-4"><input type="hidden" name="_token" value="<?= $e($token) ?>">
      <fieldset class="mb-4"><legend class="h5">Quels parcours avez-vous testés ?</legend>
        <?php foreach (['calendar_create' => 'Créer un calendrier de test', 'direct_payment' => 'Payer directement après la création', 'account_payment' => 'Reprendre et payer une commande depuis le compte', 'credit_purchase' => 'Acheter des crédits IA, si cette option était disponible'] as $value => $label): ?><label class="form-check mb-2"><input class="form-check-input" type="checkbox" name="tasks_done[]" value="<?= $e($value) ?>"><span class="form-check-label"><?= $e($label) ?></span></label><?php endforeach ?>
      </fieldset>
      <fieldset class="mb-4"><legend class="h5">Comment s’est déroulé le paiement ?</legend>
        <?php foreach (['excellent' => 'Très facilement', 'good' => 'Plutôt facilement', 'average' => 'Ni facile ni difficile', 'difficult' => 'Difficilement', 'blocked' => 'Je n’ai pas pu terminer'] as $value => $label): ?><label class="form-check mb-2"><input class="form-check-input" type="radio" name="flow_rating" value="<?= $e($value) ?>" required><span class="form-check-label"><?= $e($label) ?></span></label><?php endforeach ?>
      </fieldset>
      <fieldset class="mb-4">
        <legend class="form-label h5">À quel point le parcours était-il simple ?</legend>
        <div class="d-flex flex-wrap gap-2" role="radiogroup" aria-label="Simplicité du parcours">
          <?php foreach (range(1, 5) as $rating): $ratingId = 'ease-rating-'.$rating; ?>
            <input class="btn-check" type="radio" name="ease_rating" id="<?= $e($ratingId) ?>" value="<?= $rating ?>" autocomplete="off" required <?= $rating === 3 ? 'checked' : '' ?>>
            <label class="btn btn-outline-love px-4" for="<?= $e($ratingId) ?>"><?= $rating ?>/5</label>
          <?php endforeach ?>
        </div>
      </fieldset>
      <fieldset class="mb-4"><legend class="h5">Avez-vous rencontré un problème ?</legend>
        <?php foreach (['none' => 'Aucun', 'order_summary' => 'Récapitulatif de commande', 'billing' => 'Informations de facturation', 'stripe' => 'Page Stripe ou carte de test', 'confirmation' => 'Confirmation du paiement', 'email' => 'Courriel de confirmation', 'credits' => 'Crédits IA', 'other' => 'Autre'] as $value => $label): ?><label class="form-check mb-2"><input class="form-check-input" type="checkbox" name="issues[]" value="<?= $e($value) ?>"><span class="form-check-label"><?= $e($label) ?></span></label><?php endforeach ?>
      </fieldset>
      <div class="mb-3"><label class="form-label" for="beta-comments">Décrivez un blocage ou un point confus</label><textarea class="form-control" id="beta-comments" name="comments" rows="4" maxlength="4000"></textarea></div>
      <div class="mb-4"><label class="form-label" for="beta-improvement">Quelle amélioration vous semblerait la plus utile ?</label><textarea class="form-control" id="beta-improvement" name="improvement" rows="3" maxlength="2000"></textarea></div>
      <button class="btn btn-love" type="submit">Envoyer mes réponses</button>
    </form>
  <?php endif ?>
</section>
