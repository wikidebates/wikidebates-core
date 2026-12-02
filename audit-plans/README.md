# Propositions initiales de rationalisation (2 décembre 2026)

Lecture seule, aucun plan approuvé ni appliqué. Plans liés aux exports de l'exécution 46860010144. Lot initial : variantes de casse, d'espaces, d'apostrophes et d'accents, et titre de publication manquant lorsque le titre d'article, l'URL, la date et les autres champs coïncident et le domaine corrobore le titre de publication. Les valeurs sont déjà présentes dans le corpus ; aucune vérification externe du contenu des articles n'a été effectuée. Le choix de graphie est éditorial. Les liens, dates, éditeurs, volumes, numéros et citations ne sont pas modifiés. Les cas douteux, les changements d'attribution et les éditions différentes sont réservés à une étape ultérieure.

Statistiques avant simulation :

```json
{
	"fr": {
		"typography": 56,
		"publication": 29,
		"corrections": 85,
		"pageUses": 131,
		"occurrences": 137
	},
	"en": {
		"typography": 11,
		"publication": 4,
		"corrections": 15,
		"pageUses": 36,
		"occurrences": 39
	}
}
```

pageUses compte les usages par référence source et peut compter une page plusieurs fois. La simulation revalide les révisions courantes ; aucun script d'écriture n'est exécuté par cette branche.

## Extension du premier lot aux dates

Plans cumulatifs `*-review-with-dates.json`, à utiliser à la place du premier lot, jamais en complément après son application sans réexport. La branche de normalisation (39b87143f6ddc5eba9579c30abb742f3d5c0b6e1) vérifie les dates complètes. Chaque nouvelle proposition change uniquement une date dont les deux graphies désignent le même jour. Le format retenu existe déjà dans le corpus ; préférence au mois explicite dans la langue du wiki, sauf variante numérique largement majoritaire (afin de limiter les écritures). Pas de normalisation systématique vers un nouveau format. Quatre rapprochements FR qui se recoupent avec le premier lot restent réservés à une révision ultérieure pour éviter les chaînes et les conflits de décisions.

```json
{
	"fr": {
		"added": 16,
		"added_occurrences": 20,
		"total": 101,
		"total_occurrences": 157
	},
	"en": {
		"added": 7,
		"added_occurrences": 8,
		"total": 22,
		"total_occurrences": 47
	}
}
```
