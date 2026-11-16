<!doctype html>
<html lang="fr">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body style="margin:0;padding:28px 12px;background:#f7f2ef;font-family:Arial,Helvetica,sans-serif;color:#30282a">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;margin:0 auto;background:#fff;border:1px solid #eadfda;border-radius:16px;overflow:hidden">
    <tr><td style="padding:24px 32px;background:#9e3447;color:#fff;font-size:23px;font-weight:700">SuurpriCase</td></tr>
    <tr><td style="padding:32px">
      <p style="margin:0 0 12px;color:#9e3447;font-size:12px;font-weight:700;letter-spacing:1.5px;text-transform:uppercase">La newsletter</p>
      <h1 style="margin:0 0 22px;font-size:26px;line-height:1.3;color:#30282a"><?= $escape($subject) ?></h1>
      <div style="font-size:16px;line-height:1.75;color:#51484b"><?= $messageHtml ?></div>
    </td></tr>
    <tr><td style="padding:16px 32px;background:#f7f2ef;font-size:11px;line-height:1.5;color:#8a7d80;text-align:center">
      <a href="<?= $escape($unsubscribeUrl) ?>" style="color:#766b6e;text-decoration:underline">Se désabonner</a>
    </td></tr>
  </table>
  <p style="margin:16px auto 0;max-width:600px;text-align:center;font-size:12px;color:#8a7d80">Cet e-mail a été envoyé automatiquement. Merci de ne pas y répondre.</p>
</body>
</html>
