<a href="<?= $e($url('/tableau-de-bord')) ?>" class="link-love">← Retour à mes calendriers</a>
<div class="d-flex flex-wrap align-items-end justify-content-between gap-3 mt-3 mb-4"><div><p class="eyebrow">Formule <?= $e(ucfirst($calendar['plan'])) ?></p><h1 class="h2 mb-1"><?= count($calendar['recipients']) > 1 ? 'Calendrier partagé' : 'Calendrier de '.$e($calendar['recipient_first_name'].' '.$calendar['recipient_last_name']) ?></h1><p class="text-secondary mb-0"><?= count($calendar['recipients']) ?> destinataire(s) · Les surprises sont communes aux personnes de ce calendrier.</p></div></div>
<?php if (!empty($_GET['message'])): ?><div class="alert alert-warning"><?= $e($_GET['message']) ?></div><?php endif ?><?php if (!empty($_GET['recipient_added'])): ?><div class="alert alert-success">Destinataire ajouté. La commande est enregistrée ; le lien s’activera après paiement.</div><?php endif ?><?php if (!empty($_GET['invitation_sent'])): ?><div class="alert alert-success">L’e-mail a été envoyé au destinataire.</div><?php endif ?>
<?php if (!empty($_GET['invitation_added_to_account'])): ?><div class="alert alert-success">L’invitation a été déposée dans son compte SurpriCase. Elle apparaît dans « Mes calendriers reçus ».</div><?php endif ?>
<?php if (!empty($_GET['invitation_scheduled'])): ?><div class="alert alert-success">L’e-mail est programmé pour demain à 9 h, heure de Paris. Tu le retrouveras dans l&#39;administration.</div><?php endif ?>
<section class="form-card mb-4"><div class="d-flex flex-wrap justify-content-between align-items-start gap-3"><div><h2 class="h5 mb-1">Liens privés des destinataires</h2><p class="text-secondary mb-0">Chaque personne a son propre lien. Les cases et les surprises restent les mêmes pour tout le monde.</p></div><a class="btn btn-outline-love" href="<?= $e($url('/tableau-de-bord/calendrier/'.(int) $calendar['id'].'/destinataires/ajouter')) ?>">Ajouter un destinataire</a></div><div class="vstack gap-3 mt-3">
<?php foreach ($calendar['recipients'] as $recipient): ?>
<div class="recipient-share-item" data-copy-group>
  <div class="d-flex flex-wrap justify-content-between gap-2"><strong><?= $e($recipient['first_name'].' '.$recipient['last_name']) ?></strong><span class="badge <?= ($recipient['payment_status'] ?? '') === 'paid' ? 'text-bg-success' : 'text-bg-warning' ?>"><?= ($recipient['payment_status'] ?? '') === 'paid' ? 'Payé' : 'Paiement en attente' ?></span></div>
  <div class="small text-secondary mb-2"><?= $e($recipient['email']) ?></div>
  <div class="input-group"><input class="form-control" data-share-link readonly value="<?= $e($recipient['share_link']) ?>" aria-label="Lien de <?= $e($recipient['first_name']) ?>"><button class="btn btn-outline-love" type="button" data-copy-link>Copier</button><a class="btn btn-love" href="<?= $e($recipient['share_link']) ?>">Voir l’aperçu</a></div><span class="small text-success" data-copy-status aria-live="polite"></span>
  <details class="mt-3 invitation-editor" data-ai-url="<?= $e($url('/tableau-de-bord/calendrier/'.(int) $calendar['id'].'/destinataires/correction-ia')) ?>">
    <summary class="btn btn-outline-love">Préparer et/ou envoyer l’e-mail</summary>
    <div class="invitation-editor-heading"><p class="eyebrow mb-1">E-mail au destinataire</p><h3 class="h5 mb-0">Personnaliser et choisir l&#39;envoi</h3></div>
    <form action="<?= $e($url('/tableau-de-bord/calendrier/'.(int) $calendar['id'].'/destinataires/'.(int) $recipient['id'].'/email')) ?>" method="post" class="mt-3 invitation-email-form">
      <input type="hidden" name="_token" value="<?= $e($token) ?>">
      <fieldset class="invitation-schedule mb-3"><legend class="h6">Comment partager cette invitation ?</legend><div class="d-grid gap-2"><label class="choice-card"><input class="form-check-input" type="radio" name="delivery_option" value="now" checked><span><strong>Envoyer par e-mail maintenant</strong></span></label><label class="choice-card"><input class="form-check-input" type="radio" name="delivery_option" value="tomorrow_9"><span><strong>Programmer l’e-mail pour demain à 9 h</strong><br><span class="small text-secondary">L&#39;invitation sera envoyée à 9 h.</span></span></label><?php if (!empty($recipient['account_user_id'])): ?><label class="choice-card"><input class="form-check-input" type="radio" name="delivery_option" value="in_app"><span><strong>Déposer dans son compte SurpriCase, sans e-mail</strong><br><span class="small text-secondary">Le destinataire retrouvera le message dans « Mes calendriers reçus », avec les boutons pour ouvrir et ajouter le calendrier.</span></span></label><?php endif ?></div></fieldset>
      <label class="form-label" for="invitation-message-<?= (int) $recipient['id'] ?>">Votre message personnel <span class="text-secondary">(facultatif)</span></label>
      <textarea class="form-control" name="personal_message" id="invitation-message-<?= (int) $recipient['id'] ?>" rows="3" maxlength="2000" placeholder="Ajoutez quelques mots à votre destinataire…"></textarea>
      <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
        <?php if ($calendar['plan'] === 'pro'): ?><button class="btn btn-sm btn-outline-love" type="button" data-invitation-ai>Corriger avec l’IA · 1 boule</button><span class="small text-secondary">Crédits disponibles : <?= number_format($aiEmailBalance / 100, 2, ',', ' ') ?> €</span><?php else: ?><span class="small text-secondary">La correction IA du message est disponible avec la formule Pro.</span><?php endif ?>
        <span class="small" data-invitation-status role="status" aria-live="polite"></span>
      </div>
      <div class="border rounded-3 p-3 mt-3 bg-light" aria-label="Aperçu de l’e-mail" data-email-preview>
        <div class="small text-secondary mb-2">APERÇU DE L’E-MAIL</div><div style="max-width:560px;margin:auto;background:white;padding:22px;border-radius:12px">
          <div style="background:#9e3447;color:white;padding:12px 16px;border-radius:8px;font-weight:700">SurpriCase</div>
          <h3 class="h5 mt-3">Un calendrier vous attend !</h3>
          <p>Bonjour <?= $e($recipient['first_name']) ?>,</p>
          <p><?= $e($user['first_name'].' '.$user['last_name']) ?> vous a préparé un calendrier de l’Avent SurpriCase, avec une surprise à découvrir au fil des jours.</p>
          <p data-invitation-preview-message class="text-break" style="white-space:pre-line"></p>
          <p style="text-align:center;margin:24px 0"><a href="<?= $e($recipient['share_link']) ?>" style="display:inline-block;padding:12px 22px;border-radius:9px;background:#9e3447;color:#fff;text-decoration:none;font-weight:700">Ouvrir mon calendrier</a></p>
          <p class="small text-secondary"><strong>Quelques astuces :</strong><br>Ajoutez cette page à vos favoris. Sur iPhone, ouvrez le lien dans Safari, touchez Partager, puis Sur l’écran d’accueil. Sur Android, ouvrez le lien dans Chrome, touchez ⋮, puis Ajouter à l’écran d’accueil (ou Installer l’application si l’option apparaît).</p>
          <p class="small text-secondary">Gardez ce lien privé : il permet d’accéder à votre calendrier.</p>
          <p>À bientôt,<br><strong>L’équipe SurpriCase</strong></p>
        </div>
      </div>
      <?php if (!empty($recipient['account_user_id'])): ?><div class="border rounded-3 p-3 mt-3 bg-light" data-in-app-preview hidden aria-label="Aperçu de l’invitation dans le compte"><div class="small text-secondary mb-2">APERÇU DANS MES CALENDRIERS REÇUS</div><div style="max-width:560px;margin:auto;background:white;padding:22px;border-radius:12px"><div style="background:#9e3447;color:white;padding:12px 16px;border-radius:8px;font-weight:700">SurpriCase</div><h3 class="h5 mt-3">Un calendrier vous attend !</h3><p>Bonjour <?= $e($recipient['first_name']) ?>,</p><p><?= $e($user['first_name'].' '.$user['last_name']) ?> vous a préparé un calendrier de l’Avent SurpriCase.</p><p data-in-app-preview-message class="text-break" style="white-space:pre-line"></p><div class="d-flex flex-wrap justify-content-center gap-2 mt-4"><a class="btn btn-love" href="<?= $e($recipient['share_link']) ?>">Ouvrir mon calendrier</a><button type="button" class="btn btn-outline-love" disabled>Ajouter à mes calendriers reçus</button></div></div></div><?php endif ?>
      <button class="btn btn-love mt-3" type="submit" data-invitation-submit data-name="<?= $e($recipient['first_name']) ?>">Envoyer l’e-mail à <?= $e($recipient['first_name']) ?></button>
    </form>
  </details>
</div>
<?php endforeach ?>
</div></section>
<script>
document.querySelectorAll('.invitation-editor').forEach((editor) => {
  const form = editor.querySelector('form');
  const message = form.querySelector('textarea');
  const submitButton = form.querySelector('[data-invitation-submit]');
  const emailPreview = editor.querySelector('[data-email-preview]');
  const inAppPreview = editor.querySelector('[data-in-app-preview]');
  const preview = editor.querySelector('[data-invitation-preview-message]');
  const inAppMessagePreview = editor.querySelector('[data-in-app-preview-message]');
  const status = editor.querySelector('[data-invitation-status]');
  const syncDeliveryMode = () => {
    const mode = form.querySelector('[name=delivery_option]:checked')?.value || 'now';
    if (emailPreview) emailPreview.hidden = mode === 'in_app';
    if (inAppPreview) inAppPreview.hidden = mode !== 'in_app';
    submitButton.textContent = mode === 'in_app' ? 'Déposer dans son compte SurpriCase' : (mode === 'tomorrow_9' ? 'Programmer l’e-mail pour demain à 9 h' : 'Envoyer l’e-mail à ' + submitButton.dataset.name);
  };
  form.querySelectorAll('[name=delivery_option]').forEach((choice) => choice.addEventListener('change', syncDeliveryMode));
  syncDeliveryMode();
  const syncMessagePreviews = () => {
    if (preview) preview.textContent = message.value;
    if (inAppMessagePreview) inAppMessagePreview.textContent = message.value;
  };
  message.addEventListener('input', syncMessagePreviews);
  syncMessagePreviews();
  const aiButton = editor.querySelector('[data-invitation-ai]');
  if (!aiButton) return;
  aiButton.addEventListener('click', async () => {
    if (!message.value.trim()) { status.textContent = 'Écrivez d’abord votre message personnel.'; status.className = 'small text-danger'; return; }
    aiButton.disabled = true; status.textContent = 'Correction en cours…'; status.className = 'small text-secondary';
    const data = new FormData(); data.set('_token', form.querySelector('[name="_token"]').value); data.set('message', message.value);
    try {
      const response = await fetch(editor.dataset.aiUrl, { method: 'POST', body: data, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
      const result = await response.json();
      if (!response.ok) throw new Error(result.error || 'La correction a échoué.');
      message.value = result.text; preview.textContent = result.text; status.textContent = 'Message corrigé. Relisez-le avant l’envoi.'; status.className = 'small text-success';
    } catch (error) { status.textContent = error.message; status.className = 'small text-danger'; }
    finally { aiButton.disabled = false; }
  });
});
</script>
<section class="form-card mb-4"><h2 class="h5">Coordonnées du destinataire principal</h2><form action="<?= $e($url('/tableau-de-bord/calendrier/'.(int) $calendar['id'].'/destinataire')) ?>" method="post" class="row g-3"><input type="hidden" name="_token" value="<?= $e($token) ?>"><div class="col-sm-6"><label class="form-label" for="recipient-first">Prénom</label><input class="form-control" id="recipient-first" name="recipient_first_name" value="<?= $e($calendar['recipient_first_name']) ?>" required></div><div class="col-sm-6"><label class="form-label" for="recipient-last">Nom</label><input class="form-control" id="recipient-last" name="recipient_last_name" value="<?= $e($calendar['recipient_last_name']) ?>" required></div><div class="col-md-6"><label class="form-label" for="recipient-email">Adresse e-mail</label><input class="form-control" id="recipient-email" type="email" name="recipient_email" value="<?= $e($calendar['recipient_email']) ?>" required></div><div class="col-md-6 d-flex align-items-end"><div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="daily_reminder" value="1" id="reminder" <?= $calendar['daily_reminder'] ? 'checked' : '' ?>><label class="form-check-label" for="reminder">Rappel quotidien par e-mail</label></div></div><div class="col-12"><button class="btn btn-outline-love" type="submit">Enregistrer les coordonnées</button></div></form></section>
<section class="form-card mb-4"><div class="d-flex align-items-center gap-3"><span class="gift-option-icon" aria-hidden="true">✨</span><div><h2 class="h5 mb-1">Une surprise pour la suite</h2><p class="text-secondary mb-0">Autorisez SurpriCase à offrir au destinataire un code de réduction de 30 % sur un produit lors de sa première commande, pour les nouveaux produits lancés en janvier 2027.</p></div></div><form action="<?= $e($url('/tableau-de-bord/calendrier/'.(int) $calendar['id'].'/offre-destinataire')) ?>" method="post" class="mt-3"><input type="hidden" name="_token" value="<?= $e($token) ?>"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="allow-recipient-promo" name="allow_recipient_promo" value="1" <?= !empty($calendar['allow_recipient_promo']) ? 'checked' : '' ?>><label class="form-check-label" for="allow-recipient-promo">J’autorise l’envoi de ce code au destinataire</label></div><p class="small text-secondary ms-5">Le code sera unique, valable un an et utilisable une seule fois sur la première commande.</p><button class="btn btn-outline-love" type="submit">Enregistrer l’autorisation</button></form></section><section class="form-card mb-4"><div class="d-flex align-items-center gap-3"><span class="gift-option-icon" aria-hidden="true">🎁</span><div><h2 class="h5 mb-1">Le cadeau du 25 décembre</h2><p class="text-secondary mb-0">Ajoutez une surprise facultative à votre calendrier.</p></div></div><form action="<?= $e($url('/tableau-de-bord/calendrier/'.(int) $calendar['id'].'/cadeau-25')) ?>" method="post" class="mt-3"><input type="hidden" name="_token" value="<?= $e($token) ?>"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="include-day25" name="include_day25" value="1" <?= !empty($calendar['include_day25']) ? 'checked' : '' ?>><label class="form-check-label" for="include-day25">Inclure un cadeau pour le 25 décembre</label></div><button class="btn btn-outline-love mt-3" type="submit">Enregistrer l’option</button></form></section>
<div class="d-flex align-items-center justify-content-between mb-3"><h2 class="h4 mb-0">Les 25 cases</h2></div><div class="row g-3"><?php foreach ($days as $entry): ?><div class="col-6 col-md-4 col-xl-3"><a class="day-edit-card <?= !empty($entry['is_special']) ? 'day-edit-card-special' : '' ?>" href="<?= $e($url('/tableau-de-bord/calendrier/'.(int) $calendar['id'].'/jour/'.(int) $entry['day_number'])) ?>"><span class="day-number">Jour <?= (int) $entry['day_number'] ?><?= !empty($entry['is_special']) ? ' ✦' : '' ?></span><span class="day-preview"><?= $entry['message'] !== '' ? $e(mb_strimwidth($entry['message'], 0, 72, '…')) : 'Ajouter une phrase' ?></span><?php if (!empty($entry['images'])): ?><span class="small text-secondary"><?= count($entry['images']) ?> image(s)</span><?php else: ?><span class="small text-secondary">Aucune photo</span><?php endif ?></a></div><?php endforeach ?></div>
