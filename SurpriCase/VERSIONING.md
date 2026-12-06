# Versions et tags Git

SurpriCase suit le format `MAJEURE.FONCTIONNALITÉ.CORRECTIF` :

- le premier nombre augmente pour une évolution majeure;
- le deuxième augmente lorsqu’une fonctionnalité est ajoutée;
- le troisième augmente lorsqu’un bug est corrigé.

À chaque publication, mettre à jour `config/releases.php`, créer un tag Git correspondant à la version et pousser le commit avec son tag :

```bash
git tag -a vX.Y.Z -m "SurpriCase vX.Y.Z"
git push origin main --follow-tags
```

Chaque correction publiée reçoit donc un nouveau numéro de correctif et son propre tag. Si une publication ajoute une fonctionnalité, le numéro de fonctionnalité augmente; une version majeure augmente le premier nombre.
