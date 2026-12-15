<p class="eyebrow">Aide au compte</p>
<h1 class="h2">Demander un contrôle temporaire</h1>
<p class="text-secondary">Compte concerné : <strong><?= $e($target['first_name'].' '.$target['last_name']) ?></strong> · <?= $e($target['email']) ?></p>
<?php if (!empty($error)): ?><div class="alert alert-danger"><?= $e($error) ?></div><?php endif ?>
<section class="form-card mb-4">
  <h2 class="h5">Consentement et périmètre</h2>
  <p>La demande sera envoyée par e-mail avec le motif que vous indiquez. L’accès ne sera possible qu’après acceptation explicite. Après l’acceptation, la demande expire au bout de 5 heures si elle est donnée entre 5 h et 22 h, ou de 12 heures si elle est donnée entre 22 h et 5 h.</p>
  <p>Pendant une session active, vous pourrez consulter le compte et effectuer les actions disponibles à l’utilisateur. Les pages et actions seront journalisées ; les valeurs saisies, mots de passe, codes de connexion et données de paiement ne seront pas enregistrés. L’utilisateur pourra interrompre le contrôle à tout moment. Aucune restauration globale du compte n’est proposée.</p>
  <form method="post" action="<?= $e($url('/administration/controle/demander/'.(int) $target['id'])) ?>" class="vstack gap-3">
    <input type="hidden" name="_token" value="<?= $e($token) ?>">
    <div><label class="form-label" for="support-reason">Motif de la demande</label><textarea class="form-control" id="support-reason" name="reason" rows="4" maxlength="1000" required><?= $e($reason) ?></textarea><div class="form-text">Ce texte sera inclus dans le courriel adressé à l’utilisateur.</div></div>
    <div class="d-flex gap-2"><button class="btn btn-love" type="submit">Envoyer la demande de contrôle</button><a class="btn btn-outline-love" href="<?= $e($url('/administration/statistiques')) ?>">Annuler</a></div>
  </form>
</section>
