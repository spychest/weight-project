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
- La version initiale peut porter la valeur `null` pour la date tant qu’aucune date fiable n’a été confirmée.
- Les noms de caches PWA et les paramètres de cache des ressources suivent le cycle des ressources concernées.
