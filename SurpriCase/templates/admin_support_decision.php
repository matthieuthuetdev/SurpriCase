<?php if (empty($supportRequest)): ?>
  <section class="form-card"><h1 class="h3">Demande indisponible</h1><p class="mb-0">Cette demande a déjà été traitée ou son lien a expiré.</p></section>
<?php else: ?>
  <p class="eyebrow">SurpriCase · Votre consentement</p>
  <h1 class="h2">Demande de contrôle temporaire</h1>
  <?php if (!empty($notice)): ?><div class="alert alert-info"><?= $e($notice) ?></div><?php endif ?>
  <section class="form-card">
    <p>Bonjour <?= $e($supportRequest['first_name']) ?>, <?= $e(trim($supportRequest['admin_first_name'].' '.$supportRequest['admin_last_name'])) ?> vous demande l’accès temporaire à votre compte.</p>
    <p><strong>Motif :</strong><br><?= nl2br($e($supportRequest['reason'])) ?></p>
    <h2 class="h5">Droits accordés pendant le contrôle</h2>
    <p>L’administrateur pourra consulter les pages et données de votre compte et effectuer les actions disponibles à l’utilisateur. Les pages consultées et actions seront enregistrées dans un historique visible dans votre compte. Le contenu des champs saisis, les mots de passe, codes de connexion et données de paiement ne seront pas enregistrés.</p>
    <p>Vous pourrez interrompre le contrôle immédiatement depuis votre compte. Si vous acceptez, vous autorisez le démarrage du contrôle pendant 5 heures si vous acceptez entre 5 h et 22 h, ou pendant 12 heures si vous acceptez entre 22 h et 5 h. L’administrateur devra démarrer avant l’expiration.</p>
    <?php if ($supportRequest['status'] === 'pending'): ?><form method="post" action="<?= $e($url('/controle-compte/demande/'.$decisionToken)) ?>" class="d-flex flex-wrap gap-2"><input type="hidden" name="_token" value="<?= $e($token) ?>"><button class="btn btn-love" name="decision" value="accept" type="submit">Accepter la demande</button><button class="btn btn-outline-love" name="decision" value="decline" type="submit">Refuser</button></form><?php else: ?><div class="alert alert-success mb-0">Votre réponse a été enregistrée : <?= $supportRequest['status'] === 'accepted' ? 'demande acceptée' : 'demande refusée' ?>.</div><?php endif ?>
  </section>
<?php endif ?>
