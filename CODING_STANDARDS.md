# Conventions de développement

## Gestion des versions

### Numérotation

- **MAJOR — X.0.0** pour une évolution majeure ou une rupture de compatibilité.
- **MINOR — X.Y.0** pour un ajout de fonctionnalités ou une évolution fonctionnelle significative.
- **PATCH — X.Y.Z** pour une correction, un ajustement ergonomique ou une optimisation technique.

### Développement et publication

- Conserver le numéro pendant le développement, les tests et les corrections. Toute incrémentation requiert une autorisation humaine explicite. Une validation technique ne vaut pas autorisation de publication.
- Lors d’une publication autorisée, ajouter au fichier `resources/releases.json` l’entrée avec le nouveau numéro, sa date de publication au format `AAAA-MM-JJ` et ses notes. L’interface déduit la version actuelle de l’entrée publiée la plus récente. Le numéro et les notes changent ainsi ensemble.
- Rédiger les notes pour les utilisateurs. Préserver la confidentialité des informations techniques sensibles, des secrets et des données personnelles.
- Conserver le français dans les champs principaux. Si une version comporte une traduction anglaise, placer les notes dans `translations.en` avec les mêmes champs de texte et catégories. Le numéro et la date restent communs aux deux langues.
- La version initiale peut porter la valeur `null` pour la date tant qu’aucune date fiable n’a été confirmée.
- Les noms de caches PWA et les paramètres de cache des ressources suivent le cycle des ressources concernées.

## Confidentialité des succès communautaires

- Les titres, descriptions et illustrations communautaires peuvent évoquer l’utilisation de l’application, les nombres ou séries de saisies, les fonctionnalités utilisées et l’atteinte d’un objectif sans en indiquer la valeur.
- Les données de suivi restent privées, notamment le poids, la variation de poids, l’IMC, les calories, les distances, les vitesses et les pourcentages de progression physique. Examiner aussi ce qu’un titre, une illustration, son nom de fichier ou un texte accessible permet de déduire. Une condition interne peut exploiter ces données. La projection communautaire affiche le titre, l’illustration et la description vérifiés. Si la description personnelle révèle un détail confidentiel, comme le fournisseur de connexion, utiliser une formulation neutre dans `CommunityAchievementSource`. La condition et la progression réelle restent privées.
- Pour chaque ajout ou changement de succès, vérifier le titre, la description et le SVG, puis mettre à jour l’empreinte correspondante dans `resources/achievements/community-reviewed.json` uniquement après validation. Calculer le SHA-256 UTF-8 du titre, de la description, du chemin du SVG et du contenu du SVG, joints par un saut de ligne LF, avec les fins de ligne du SVG normalisées en LF. Une définition modifiée sans validation est masquée immédiatement.
- Après les migrations et avant le redémarrage de PHP-FPM, `deploy.sh` lance automatiquement `project:achievements:remove-unsafe-publications --apply`. Le nettoyage supprime les publications dont la définition présente au catalogue ne passe plus la validation. La base supprime leurs réactions en cascade. Les succès acquis et les traces d’unicité des retraits volontaires sont conservés. Une erreur de nettoyage interrompt le script de déploiement.
- Si un succès est retiré du catalogue sans motif de confidentialité, son identifiant et son déblocage historique sont conservés. Les publications associées affichent une définition générique.
