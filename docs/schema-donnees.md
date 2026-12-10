# Schéma de données — Vague 1

Convention : tous les enregistrements "métiers créés via un wizard" portent un
`status` `draft` / `confirmed` (voir section UX). `created_by`/`updated_by`
partout où pertinent pour l'audit (`spatie/laravel-activitylog` en complément,
pas en remplacement).

---

## 1. Common (partagé par tous les domaines)

### `enum_options`
Listes de choix dynamiques, gérables en admin sans déploiement.

| Colonne | Type | Notes |
|---|---|---|
| id | bigint PK | |
| enum_type | string | ex: `disease.category`, `expense.category`, `appointment.status` |
| domain | string, nullable | pour scoper par contexte si besoin |
| code | string | valeur technique stable |
| label | json (translatable) | FR/EN/AR... |
| parent_id | fk self, nullable | options imbriquées |
| order | int | |
| active | bool | |
| properties | json, nullable | métadonnées libres |

✅ **CRUD admin implémenté (2026-08-21)** — `EnumOptionController`
(super_admin uniquement, `app/Domains/Common/Http/Controllers/Admin/`,
premier controller sous `Common`), page Inertia `Admin/EnumOptions/Index.vue`.
`enum_type` est un champ texte libre (pas une liste fixe) — cohérent
avec le principe même d'`EnumOption` : un nouveau type apparaît dès
qu'un domaine crée sa première option sous ce type, jamais par
migration. `code` unique **par `enum_type`**. `label` (JSON,
`array` cast plutôt que `HasTranslations` — voir docblock du modèle)
édité en `{fr, en}` via `AppTranslatableInput.vue`, comme les six CRUD
de la session précédente. `parent_id` non exposé dans le formulaire —
sans usage réel dans ce projet à ce jour (voir CLAUDE.md "Wizard
Treatment...").

### `model_options` (pivot polymorphe)
`model_type`, `model_id`, `option_id` (fk `enum_options`)

---

## 2. Core

### `zones`
Regroupement géographique de pays (ex. Afrique du Nord, Europe) — niveau
utilisé pour les statistiques par zone, au-dessus du pays.

id · code · name (translatable) · order · active · timestamps

✅ **CRUD admin implémenté (2026-08-21)** — `ZoneController` (super_admin
uniquement, `ZonePolicy` même pattern que `CenterPolicy`), page Inertia
`Admin/Zones/Index.vue`. Premier CRUD éditant `name` (traduisible) via
le nouveau wrapper `AppTranslatableInput.vue` (voir CLAUDE.md "CRUD
admin pour les données de référence seedées"). Pas de générateur de
code — `code` est un slug court libre, saisi directement.

### `countries`
id · zone_id (fk `zones`, nullable) · code (2 chiffres, unique) ·
name (translatable) · active · timestamps

✅ **CRUD admin implémenté (2026-08-21)** — `CountryController`
(super_admin uniquement), page Inertia `Admin/Countries/Index.vue`.
Permet d'assigner/réassigner `zone_id` (select nullable) — c'est le
besoin concret qui motivait ce lot, les 9 pays sans zone restent
assignables depuis l'admin (voir "Points ouverts" du README pour la
décision de contenu, toujours ouverte). Pas de générateur de code (le
`code` 2 chiffres est attribué par le document source, pas
auto-incrémenté).

### `centers`
id · country_id (fk) · code (2 chiffres, unique **par pays**) · name ·
city, nullable · address · phone · email · active · payroll_mode (enum
PHP `PayrollMode` : `pool_sharing`/`conventional`, défaut
`pool_sharing` — voir section 6ter) · timestamps

✅ **CRUD admin implémenté (2026-08-20)** — `CenterController` (super_admin
uniquement, `CenterPolicy` bloque tout le reste), page Inertia
`Admin/Centers/Index.vue`, nav "Centres" visible seulement pour
`is_super_admin` (nouveau prop partagé par `HandleInertiaRequests`).
`code` est **auto-suggéré** (prochain code libre dans le pays,
`CenterCodeGenerator::suggestNext()`, endpoint `GET
admin/centers/next-code`) **mais reste éditable** dans le formulaire —
certains pays attribuent déjà leurs propres numéros de centre (voir
CLAUDE.md "identifiant du compte du centre"). Validé unique par pays
côté formulaire (`StoreCenterRequest`/`UpdateCenterRequest`) en plus du
`CenterObserver` (défense en profondeur, même précédent que
`diploma_number`/`matricule` sur `practitioners`).

### `grades`
Grade du soignant (Junior/Confirmé/Senior...) — porte le `coefficient`
utilisé dans le calcul de paie (voir section 6bis). Table dédiée (pas un
`enum_option`) car elle porte des règles métier, pas juste un libellé.

id · code · label (translatable) · coefficient (décimal, multiplicateur
— ex. 1.00/1.15/1.30) · order · active · timestamps

### `users`
id · name · email (unique) · password · locale (préférence UI) ·
is_active · email_verified_at · timestamps
→ table pivot `spatie/laravel-permission` en **mode teams**, `team_id` =
`center_id` (un manager/soignant a un rôle scopé à son centre ; les
rôles `super_admin`/`admin` sont sans team réelle, assignés sous la
team sentinelle `0` — `model_has_roles.team_id` est `NOT NULL`, voir
`RolesAndPermissionsSeeder`).

✅ **Gestion des comptes (Phase 1, 2026-08-25)** — `is_active` (colonne
déjà présente depuis une migration antérieure, jamais réellement
exploitée jusqu'ici) bloque désormais la connexion
(`AuthenticatedSessionController::store()`, vérifié juste après
`Auth::attempt()` — pas via un listener sur `Attempting`, qui n'a pas
encore le `User` résolu à ce stade). Deux modes de création
(`UserController::store()`) :
- **Direct** : mot de passe choisi par l'admin, `email_verified_at`
  posé immédiatement (`now()`) — l'admin vouche pour l'adresse.
- **Invitation** : mot de passe aléatoire jetable jamais communiqué,
  `email_verified_at = null`, `WelcomeSetPasswordNotification` envoie
  un lien vers la route `password.reset` **déjà existante** (générée
  via `Password::createToken()`) — pas de colonne
  `invitation_token`/`invited_at` custom, le password broker natif de
  Laravel est réutilisé tel quel. `MarkEmailVerifiedOnPasswordReset`
  (listener sur `Illuminate\Auth\Events\PasswordReset`, enregistré
  manuellement dans `AppServiceProvider::boot()` — l'auto-discovery de
  Laravel ne scanne que `app/Listeners`, pas les sous-dossiers de
  domaine) marque l'email vérifié dès que l'utilisateur clique le lien
  et définit son mot de passe, sans étape de vérification séparée.

⚠️ **Piège de validation trouvé en vérification navigateur** — le
formulaire frontend envoie toujours `password`/`password_confirmation`
(chaînes vides en mode invitation, jamais absentes). Empiler
`'prohibited'` et `Password::defaults()` dans le même tableau de règles
ne suffit pas : `Password::defaults()` s'exécute quand même contre la
valeur vide, échec de validation silencieux (redirection 302 vers la
page précédente avec erreurs en session, aucune exception côté serveur
— long à diagnostiquer). Fix dans `StoreUserRequest::rules()` : deux
branches de règles complètement séparées selon `creation_mode`, jamais
`prohibited` et `Password::defaults()` dans le même tableau. **Ce même
piège s'est reproduit deux fois en Phase 2** (`matricule`/
`creation_mode` sur `StorePractitionerRequest`, voir section
`practitioners` — Inertia's `useForm()` soumet toujours tous les
champs, même masqués par `v-if`, `'prohibited'` n'est fiable que si le
frontend vide vraiment le champ avant soumission, sinon préférer
`nullable` quand le contrôleur ignore la valeur de toute façon).

✅ **Rôle `practitioner` et centre actif multi-centre (Phase 2,
2026-08-25)** — contrairement à `manager` (un seul centre géré,
`User::managedCenterId()`), un `practitioner` peut être scopé sur
plusieurs centres à la fois (`User::accessibleCenterIds()`, raw query
non scopée sur `model_has_roles`/`roles` filtrée sur le rôle
`practitioner`, même famille que `isSuperAdmin()`/`managedCenterId()`).
`EnsureCenterAccess` (middleware existant, étendu) résout le centre
actif de la requête dans cet ordre : `managedCenterId()` (manager,
inchangé) → sinon `session('active_center_id')` si présent et
toujours accessible → sinon **auto-sélection du premier centre
accessible**, posée en session automatiquement. **Pas d'écran de choix
obligatoire** (décision explicite : plus simple qu'un `SelectCenter.vue`
bloquant, le practitioner peut changer à tout moment via le sélecteur
`AppCenterSwitcher.vue` dans l'app-bar, visible seulement si plus d'un
centre accessible). `POST admin/active-center`
(`ActiveCenterController`) change la sélection, revalidée contre
`accessibleCenterIds()` à chaque fois (rejet si le centre demandé n'y
figure pas).

`PatientPolicy`/`TreatmentPolicy::viewAny()`/`view()` fonctionnent
nativement pour `practitioner` via `$user->can(...)` (contrairement à
`admin`/`super_admin`, ce rôle est scopé par team comme `manager` —
pas de contournement `before()` nécessaire). Seules `patients.view`/
`treatments.view` sont accordées à ce rôle (`RolePermissions::
practitioner()`) — jamais `create`/`update`/`delete`, qui restent
`manager`-only. `PatientController::edit()` autorise désormais `view`
(pas `update`) pour permettre la consultation lecture-seule, expose
`can_update` (bool) pour que `Form.vue`/`PatientInfoForm.vue`
désactivent le formulaire (`<fieldset disabled>`) sans dupliquer la
page. Même principe côté listes (`can_create` sur `Patients/Index.vue`
et `Treatments/Index.vue`, masque les boutons de création/édition/
suppression).

### `notifications` — **implémenté** (2026-08-25)
Table standard Laravel (`php artisan notifications:table`), pas
préfixée par domaine (référentiel `Common`-like, polymorphe
`notifiable_type`/`notifiable_id`). Canal `database` uniquement en
Phase 1 (`ManagerAssignedNotification`) — pas de broadcasting temps
réel. Phase 2 ajoute `PractitionerJoinedCenterNotification`
(`app/Domains/Practitioners/Notifications/`), mail **et** database
cette fois (contrairement à `ManagerAssignedNotification`) : un
practitioner déjà connecté sur un autre centre doit être notifié de
façon visible d'un changement d'accès qui peut se produire pendant
qu'il travaille. Cloche `AppNotificationBell.vue` dans l'app-bar,
rafraîchie au clic (pas de polling).

### `practitioners` (soignants)
| Colonne | Type | Notes |
|---|---|---|
| id | bigint PK | |
| first_name | string | **ajouté 2026-08-21** — absent depuis la création du domaine, seul `matricule`/`full_code` identifiaient un praticien jusque-là (repéré par l'utilisateur en voyant "Praticien : 0116694" dans le dossier patient) |
| last_name | string | **ajouté 2026-08-21**, voir `first_name` |
| user_id | fk `users`, nullable, **unique (2026-08-25)** | un soignant peut ne pas avoir de compte de connexion (juste référencé) ; unique = un compte `User` ne peut jamais être lié qu'à une seule ligne `Practitioner`, même s'il a accès à plusieurs centres (voir Phase 2 ci-dessous) |
| center_id | fk `centers` | |
| grade_id | fk `grades`, nullable | porte le coefficient utilisé dans le calcul de paie |
| matricule | string(3) | dernier segment du code — **renommé depuis `diploma_number` le 2026-08-20** (le mot "diplôme" prêtait à confusion : un matricule n'est pas toujours un vrai numéro de diplôme) |
| full_code | string(7), généré | `country.code + center.code + matricule`, unique |
| phone | string, nullable | ajouté 2026-08-21 |
| address | string, nullable | ajouté 2026-08-21 |
| email | string, nullable | ajouté 2026-08-21 |
| level | int, nullable | préparation système de niveaux/examens (vague 3) |
| hired_at | date, nullable | |
| timestamps | | |

Statut (actif/inactif) → `spatie/laravel-model-status` (`HasStatuses`),
plus l'historique associé (utile pour tracer une suspension temporaire).

Unicité en deux temps : `full_code` est unique en base (contrainte SQL,
dernier filet de sécurité), mais la validation formulaire porte sur
`matricule` scopé par `center_id`
(`Rule::unique('practitioners')->where('center_id', ...)` dans
`StorePractitionerRequest`) — c'est ce champ que l'utilisateur saisit
réellement, `full_code` étant généré. Valider le champ saisi plutôt que
le champ généré évite qu'un doublon remonte comme une exception SQL au
lieu d'une erreur de formulaire.

✅ **Auto-suggestion + édition libre (2026-08-20)** — comme
`centers.code`, `matricule` est auto-suggéré (prochain numéro libre
dans le centre, `PractitionerCodeGenerator::suggestNextMatricule()`,
endpoint `GET admin/practitioners/next-matricule`) mais reste
éditable : un manager qui a déjà un vrai numéro de diplôme/registre
peut le saisir directement à la place de la suggestion.

✅ **Comptes practitioner multi-centres (Phase 2, 2026-08-25)** — un
`Practitioner` (une ligne, un seul centre `center_id` — inchangé) peut
avoir son `User` lié (`user_id`) accessible sur **plusieurs** centres
en même temps, via plusieurs assignations `practitioner` dans
`model_has_roles` (une par centre, jamais remplacées — voir
`PractitionerController::grantPractitionerAccessToCenter()`, additive
contrairement à `UserController::assignRole()` qui écrase tout).
`User::accessibleCenterIds()` liste ces centres. Deux façons d'obtenir
cet accès depuis le formulaire de création Praticien (toggle "Donner
un accès à l'application") :
- **Nouveau compte** : email inconnu → crée `User` + lie
  `Practitioner.user_id` + assigne `practitioner` sur ce centre
  (comportement identique à la création manager/admin en Phase 1 :
  direct ou invitation par email, mot de passe natif Laravel).
- **Auto-jonction** : email déjà lié à un `Practitioner` existant
  (peu importe le centre d'origine) → **aucune nouvelle ligne
  `Practitioner` créée** — juste une assignation `practitioner`
  supplémentaire sur ce nouveau centre pour le `User` déjà existant.
  Aucune étape d'acceptation, notification immédiate (mail +
  database, `PractitionerJoinedCenterNotification`).
- **Email déjà pris par un compte non-practitioner** (admin/manager) →
  rejeté, message clair (`PractitionerAccountResolver`).

⚠️ **Piège de validation rencontré deux fois d'affilée en vérification
navigateur** — `useForm()` d'Inertia soumet toujours tous les champs
du formulaire, même ceux masqués par `v-if` côté template (ex.
`matricule`/`creation_mode`/`first_name`/`last_name`, masqués une fois
l'auto-jonction détectée). `'prohibited'` sur ces champs dans
`StorePractitionerRequest` rejetait donc la requête avec une valeur
résiduelle non vide, produisant un 302 de redirection-back qui
ressemblait exactement à un vrai succès (même URL cible que l'index).
Fix : ces champs sont `nullable` (acceptés mais jamais lus par
`store()` dans la branche d'auto-jonction, qui retourne avant de les
toucher) plutôt que `prohibited` — voir CLAUDE.md "Gestion des comptes
practitioner multi-centres" pour le détail du diagnostic.

---

## 3. Patients

### `patients`
id · client_uuid, uuid nullable unique (généré côté client au premier
brouillon, voir plus bas) · first_name, nullable · last_name, nullable ·
gender, nullable · birth_date, nullable · phone, nullable · email,
nullable · city, nullable · country_id, nullable (résidence) ·
intake_center_id (fk `centers`, centre d'accueil initial, seul champ
métier requis dès la création du brouillon avec `created_by`) ·
patient_number, string(4) nullable, généré automatiquement (voir
plus bas) · emergency_contact_name, nullable · emergency_contact_phone,
nullable · notes, nullable · created_by (fk `users`) · timestamps ·
unique(intake_center_id, patient_number)
→ statut (draft/confirmed) via `spatie/laravel-model-status` — premier
usage réel du trait dans la codebase (voir CLAUDE.md).

✅ **`patient_number` (2026-08-20)** — 4 chiffres, auto-généré à la
création du brouillon (`PatientNumberGenerator::next()`, prochain
numéro libre dans `intake_center_id`), **jamais modifiable** ensuite
(contrairement à `matricule`/`centers.code` qui restent éditables :
l'utilisateur n'a demandé l'auto+manuel que pour ces deux-là).
L'identifiant complet affiché à l'utilisateur (ex. "01010001") est
`country.code + center.code + patient_number`, composé côté frontend
(`Index.vue`), pas stocké tel quel en base — même logique que
`practitioners.full_code`, mais sans colonne générée dédiée puisque
rien d'autre n'a besoin de filtrer/trier dessus pour l'instant.

⚠️ Presque toutes les colonnes métier sont nullable en base — volontaire,
conséquence directe du wizard résilient (CLAUDE.md "UX — wizards
résilients") : un brouillon peut être incomplet par construction. La
validation `required` (first_name/last_name/gender/phone/city/
intake_center_id) n'existe qu'au niveau applicatif, dans
`ConfirmPatientRequest`, déclenchée uniquement à la transition
`draft` → `confirmed`.

`client_uuid` rend le tout premier `POST` (création du brouillon)
idempotent côté serveur — voir `PatientController::storeDraft()` :
si la réponse HTTP est perdue et que le frontend retente avec le même
`client_uuid`, le serveur retrouve le brouillon existant au lieu d'en
créer un doublon.

### `external_medical_records`
**Historique médical conventionnel** (médecin/hôpital), pour comparaison
uniquement — jamais traité comme donnée clinique du domaine.

id · patient_id (fk) · condition_label · doctor_or_institution (texte libre)
· treatment_description · period_start, nullable · period_end, nullable ·
perceived_result (texte libre ou énuméré) · attachment_media_id, nullable
(`spatie/laravel-medialibrary`) · notes · timestamps

### `disease_categories`
Les catégories n'ont pas toutes la même nature (ex. catégories 1-7 =
type "maladie", généralement traitées par les médecins ; type "blocages" ;
type "symboles") — le `type` est lui-même un `enum_option`
(`enum_type = disease_category.type`), donc un nouveau type s'ajoute en
admin, sans migration.

**Ordre d'affichage (2026-08-24)** : `order` (tri d'affichage uniquement,
sans lien avec `code`) place désormais Blocages en premier (`order=1`),
Symboles en second (`order=2`), puis les 7 catégories "maladie"
(`order=3..9`) — les `code` ne changent pas (Blocages reste `8`,
Symboles est `0`). Catégorie "Cauchemars" (`code=9`, type `NIGHTMARE`)
**retirée** le 2026-08-24 : n'avait jamais de contenu source réel (deux
maladies placeholder 901/902), remplacée par "Symboles" (`code=0`, type
`SYMBOL`, 69 maladies — une liste de symboles rapportés en séance,
contenu réel fourni par l'utilisateur, pas un placeholder).

id · type_option_id (fk `enum_options`) · code · label (translatable) ·
icon (string, nullable — nom d'icône mdi, ex. "mdi-stomach", **ajouté
2026-08-25**) · order · active · timestamps

Les 9 catégories ont chacune une icône distincte assignée dans
`DiseaseCategorySeeder.php` (2026-08-25) : Blocages=`mdi-lock-outline`,
Symboles=`mdi-shape-outline`, Maladies digestives=`mdi-stomach`,
Maladies de la peau=`mdi-bandage`, Maladies du sexe=
`mdi-gender-male-female`, Maladies mentales et cérébrales=`mdi-brain`,
Maladies infectieuses=`mdi-virus`, La poitrine et les yeux=
`mdi-eye-outline`, Maladies héréditaires et cancer=`mdi-dna` — le
seeder `->update(['icon' => ...])` explicitement après le
`firstOrCreate` (pas seulement dans son bloc `create`) pour que ce
champ se backfill sur des lignes déjà seedées lors d'un simple
`php artisan db:seed --class=DiseaseCategorySeeder`, sans exiger un
`migrate:fresh`.

Affiché sur la card de catégorie de l'étape "Maladies" du wizard
Treatment — icône dans un badge circulaire (`v-avatar`), libellé en
dessous, compteur du nombre de maladies déjà sélectionnées dans cette
catégorie en `v-badge` sur le coin de l'icône. Rendu directement dans
`TreatmentWizardDialog.vue` (pas via les props `title`/`icon` d'`AppCard`
— ce layout, plus élaboré qu'un simple titre, utilise `AppCard` comme
coquille cliquable/sélectionnable mais compose son propre contenu dans
le slot par défaut). Catégorie sans icône : icône générique
`mdi-shape-outline` affichée à la place (jamais de badge vide).

✅ **CRUD admin implémenté (2026-08-21)** — `DiseaseCategoryController`
(super_admin uniquement), page Inertia `Admin/DiseaseCategories/Index.vue`.
`type_option_id` choisi via select alimenté par les `enum_options`
existantes (`enum_type = 'disease_category.type'`) — pas de CRUD dédié
pour `EnumOption` lui-même, ce set (ILLNESS/BLOCKAGE/SYMBOL, `NIGHTMARE`
retiré le 2026-08-24) est fermé dans la pratique actuelle. Resource d'admin séparée
(`DiseaseCategoryAdminResource`, expose `label` en `{fr,en}` via
`getTranslations()`) de la Resource en lecture seule existante
(`DiseaseCategoryResource`, string résolue, consommée par le wizard
Treatment) — voir CLAUDE.md pour le raisonnement complet.

### `diseases`
id · disease_category_id (fk) · code (3 chiffres, unique par catégorie) ·
label (translatable) · description (translatable, json, nullable) ·
default_duration_months · active · timestamps

✅ **CRUD admin implémenté (2026-08-21)** — `DiseaseController`
(super_admin uniquement), page Inertia `Admin/Diseases/Index.vue`.
`code` **auto-suggéré mais éditable** (`DiseaseCodeGenerator::
suggestNext()`, `GET admin/diseases/next-code?category_id=X`), même
mécanisme que `centers.code`/`practitioners.matricule`. Resource
d'admin séparée (`DiseaseAdminResource`) de la Resource en lecture
seule existante (`DiseaseResource`) — même raisonnement que
`DiseaseCategoryAdminResource` ci-dessus.

⚠️ **`description` jamais exposée au wizard Treatment avant le
2026-08-25** — la colonne existe depuis le tout premier seed (87 des
172 maladies ont un vrai contenu), mais `DiseaseResource` (celle
consommée par `TreatmentWizardDialog`) ne la retournait pas. Ajoutée
au `toArray()` de `DiseaseResource` — affichée en info-bulle (icône
`mdi-information-outline`, uniquement si non vide) à côté de chaque
maladie dans le wizard, pour que le praticien sache exactement ce que
couvre une maladie sans deviner depuis le seul libellé. `DiseaseAdminResource`
n'a pas eu besoin de ce changement, elle exposait déjà `description`
(champ éditable du formulaire admin).

### `disease_subcases`
Sous-cas d'un blocage (ex. sous "Travail" (801) : "Pas de travail",
"Travail médiocre"...) — présents uniquement pour la catégorie 8
(Blocages) dans les données actuelles, mais table générique, pas
spécifique aux blocages, réutilisable si un besoin similaire apparaît
ailleurs.

id · disease_id (fk `diseases`) · label (translatable) ·
description (translatable, json, nullable) · order · active · timestamps

✅ **Décidé (2026-08-20, session `feature/treatments`)** : pas de lien
structurel vers `treatment_diseases` pour l'instant — le
pivot reste `treatment_id`/`disease_id` sans colonne `subcase_id`. Si
le besoin réapparaît (stats/filtres par sous-cas précis), l'ajouter
plus tard reste un changement localisé (colonne nullable + migration),
pas une refonte.

⚠️ **Audit d'optimisation (2026-08-20)** : `disease_subcases` est la
seule table du domaine Patients référencée **uniquement** par le
modèle et le seeder — aucun controller, aucune UI, aucune requête
métier ne la lit à ce jour (confirmé par grep sur toute la codebase).
À cette date, jugée non supprimable : elle portait les 19 vrais
sous-cas extraits du document source (voir CLAUDE.md "Sous-cas des
blocages"), une vraie donnée métier en attente de son premier usage.

🔄 **Révisé le 2026-08-25** : le contenu des 19 sous-cas (801-804) a été
fusionné directement dans `diseases.description` de leur maladie parente
(format "Libellé : détail; Libellé : détail; ..." séparé par
point-virgule — 803 n'a que des libellés, sans détail source) : c'est
`description` qui est réellement affichée au praticien (info-bulle dans
le wizard Treatment, voir plus haut), jamais `disease_subcases`. Cette
table est donc désormais **candidate à la suppression** (décision
utilisateur) — le seeder continue de la peupler pour l'instant (pas
encore retirée du code), mais elle est prévue pour être droppée une
fois confirmé que rien d'autre n'en dépend. Ne pas réintroduire de
nouveau contenu dans `disease_subcases` sans repasser par `description`
en parallèle tant que la table existe encore.

### `treatments` — **implémenté** (2026-08-20)
Un traitement = un parcours de soin pour un patient, chez un soignant,
sur une période. Même pattern wizard résilient que `patients`
(`client_uuid`, statuts `draft`/`confirmed` réellement câblés).

id · client_uuid, uuid nullable unique · patient_id (fk, **requis dès
le draft** — contrairement à `patients`, un traitement sans patient
n'a pas de sens même en brouillon) · practitioner_id (fk, nullable) ·
center_id (fk, nullable) · started_at, nullable · ended_at, nullable ·
outcome (enum: cured/not_cured/percentage), nullable ·
outcome_percentage (1-99), nullable · notes · **closure_reason**
(string(20) nullable — voir ci-dessous) · created_by · timestamps
→ statut (draft/confirmed/ongoing/closed) via `spatie/laravel-model-status`
— **les 4 sont désormais câblés (2026-08-20, session "Statut global
Treatment")** : `confirm()` fait passer `confirmed` puis `ongoing` dans
la même requête (pas d'étape manuelle intermédiaire), `closed` est
atteint soit automatiquement (`Treatment::refreshClosureStatus()`,
appelé après chaque écriture de `treatment_session_disease_progress` —
`TreatmentController::confirm()`, `TreatmentSessionController::store()`/
`update()` — dès que chaque maladie rattachée a un résultat final, non
`ongoing`), soit manuellement (`Treatment::manualClose()`, route `POST
admin/treatments/{treatment}/close`, `CloseTreatmentRequest`, réservée
à un traitement `ongoing`).

**Réouverture (2026-08-21)** : `Treatment::reopen()` (route `POST
admin/treatments/{treatment}/reopen`, `ReopenTreatmentRequest`, réservée
à un traitement `closed`) repasse le traitement à `ongoing` et efface
`closure_reason`. Réservée aux managers/super_admin — aujourd'hui c'est
implicite (aucun compte de connexion à privilège inférieur n'existe
encore, voir `TreatmentPolicy::reopen()`), mais à garder ainsi
explicitement le jour où des comptes raqi individuels existeront
(demande explicite de l'utilisateur, pas juste un oubli).

`closure_reason` (posé uniquement quand statut = `closed`) : `resolved`
(auto, toutes les maladies rattachées résolues) / `lost_to_follow_up`
/ `protocol_not_followed` / `closed_manually` (les trois derniers via
clôture manuelle uniquement — `resolved` est explicitement rejeté sur
l'endpoint manuel, c'est une valeur calculée, jamais choisie).
`lost_to_follow_up`/`protocol_not_followed` viennent tous deux du brief
client (`Untitled-3`, "perdu de vue... deux semaines après la date
butoir" + "n'ont pas poursuivi le traitement") — groupés en une seule
valeur au départ, **scindés en deux le 2026-08-23** pour que les futures
stats de reporting distinguent "injoignable" (`lost_to_follow_up`) de
"joignable mais protocole non suivi" (`protocol_not_followed`, séances/
soins abandonnés en cours de route) ; `closed_manually` couvre tout le
reste (transfert, décès, arrêt médical...) — non demandé explicitement
par le client, ajouté pour ne pas bloquer un patient sur un cas hors
périmètre du document source.

**Statut patient dérivé (2026-08-23)** : `patients` n'a pas de colonne
`status` indépendante pour l'état affiché à l'écran
(actif/terminé/injoignable/arrêté/autre) — `Patient::derivedStatus()`
le calcule à la volée depuis le statut/`closure_reason` du traitement
le plus récent du patient (`Patient::latestTreatment()`), pour que les
deux ne puissent jamais diverger. Mapping complet documenté dans
CLAUDE.md (section "Motif de clôture `protocol_not_followed`, statut
patient dérivé..."). Rien de nouveau en base — uniquement une méthode
calculée sur le modèle, exposée aux props Inertia par
`PatientController::edit()`.

**Garde-fou anti-confusion séance/traitement** : `StoreTreatmentDraftRequest`
refuse de créer un nouveau traitement (`patient_id`) tant que le
patient a déjà un traitement `ongoing` — évite qu'un raqi pensant
loguer une séance/RDV crée par erreur un nouveau traitement. Contourné
uniquement pour le replay idempotent d'un `client_uuid` déjà existant
(retry réseau sur le même brouillon), jamais pour un vrai nouveau
traitement. Front-end : bouton "Ajouter un traitement" désactivé côté
`Patients/Form.vue` tant qu'un traitement `ongoing` existe, bouton
"Clôturer" dédié sur la carte du traitement en cours
(`TreatmentCloseDialog.vue`).

### `treatment_diseases` (pivot) — **implémenté**
treatment_id (fk) · disease_id (fk) — clé composite, pas d'id propre ·
**actively_tracked** (boolean, default `true`, voir ci-dessous). Reste
volontairement simple par ailleurs (2026-08-20) : dit juste "cette
maladie fait partie de ce traitement", ne porte aucun autre
statut/outcome — le suivi réel vit dans
`treatment_session_disease_progress` (historisé par séance, voir plus
bas), pas ici.

**Suivi actif vs maladie secondaire (2026-08-23)** : `actively_tracked`
distingue une maladie que le traitement doit évaluer à chaque séance
d'une maladie que le patient a, mais qui n'est pas la raison du suivi —
avant cette colonne, `treatment_diseases` était binaire (une maladie
attachée était automatiquement obligatoire à chaque séance, sans
entre-deux). Défaut `true` pour préserver le comportement des lignes
existantes (rien ne devient "secondaire" rétroactivement). Basculable
librement à tout moment via le wizard (`TreatmentWizardDialog`, un
toggle "Suivi actif à chaque séance" par maladie sélectionnée), y
compris sur un traitement déjà confirmé — **ce n'est pas soumis à la
même règle de verrouillage que le retrait complet** (voir
"Verrouillage post-suivi" ci-dessous) : désactiver le suivi actif d'une
maladie qui a déjà du progress reste toujours autorisé, elle garde son
historique, elle sort juste de l'évaluation obligatoire des séances
futures.

Effets :
- `Treatment::hasUnresolvedDiseases()`/l'auto-clôture
  (`refreshClosureStatus()`) ne considèrent que les maladies
  `actively_tracked = true` (`$this->diseases()->wherePivot('actively_tracked', true)`)
  — une maladie désactivée ne bloque plus jamais la clôture automatique
  du traitement.
- `TreatmentSessionDialog` (onglet "Suivi des maladies") n'affiche que
  les maladies actives — aucune saisie obligatoire pour une maladie
  désactivée.
- `TreatmentCard` affiche les maladies désactivées en chip discrète
  (`outlined`, sans couleur de statut, icône "non suivie") plutôt
  qu'avec la couleur de statut habituelle.

Payload : deux arrays séparés côté formulaire plutôt qu'un seul array
d'objets — `disease_ids` (inchangé) + `actively_tracked_disease_ids`
(sous-ensemble de `disease_ids`, validé comme tel via `Rule::in()` dans
les trois FormRequests concernées). Choisi pour rester un diff minimal
sur la validation Laravel existante et sur l'état du wizard
(`selectedDiseaseIds`/`isDiseaseLocked()` inchangés), au prix d'un
deuxième champ plutôt qu'une forme unique — discuté et tranché
explicitement avec l'utilisateur avant implémentation.
`TreatmentController::syncDiseases()` (privée) centralise le calcul
`sync()` avec attributs pivot pour les trois écritures
(`storeDraft`/`updateDraft`/`confirm`), pour que les trois ne
divergent jamais sur comment ce flag est appliqué.

**Verrouillage post-suivi (2026-08-22)** : `treatment_diseases`
`cascadeOnDelete` sur `treatment_session_disease_progress` (via
`treatment_sessions`), mais rien n'empêchait avant cette date de
retirer une maladie de `disease_ids` — depuis le wizard rouvert sur un
traitement déjà confirmé — alors même qu'elle avait déjà des lignes de
suivi enregistrées, laissant ces lignes orphelines. Règle actée :
- Tant qu'un traitement n'a **aucune** `treatment_session`, `disease_ids`
  reste librement modifiable (ajout et retrait) — comportement inchangé.
- Dès qu'une session existe, une maladie ayant au moins une ligne dans
  `treatment_session_disease_progress` (peu importe son `outcome`, même
  `ongoing`) ne peut plus être retirée de `disease_ids` — seulement
  ajoutée (extension de périmètre, jamais de perte de données).
- Appliqué côté serveur dans `UpdateTreatmentDraftRequest::withValidator()`
  (source de vérité), via `Treatment::latestOutcomePerDisease()`
  (factorisée depuis `hasUnresolvedDiseases()`, qui l'utilise aussi).
  Côté client, `TreatmentResource`/`TreatmentController::edit()`
  exposent `locked_disease_ids` (même calcul) pour que
  `TreatmentWizardDialog` désactive les checkboxes correspondantes
  avant même la soumission, plutôt que de laisser l'utilisateur
  découvrir le blocage seulement à l'échec de validation.

### `treatment_sessions` (séances individuelles) — **implémenté** (2026-08-20)
CRUD simple (pas le pattern wizard résilient — une séance est une
saisie courte en une fois, pas un formulaire long autosauvegardé, donc
pas de `client_uuid`/draft/confirm/`HasStatuses`).

id · treatment_id (fk) · practitioner_id (fk, nullable, peut différer
si réassignation) · session_date, nullable · duration_minutes,
nullable · modality (string(20), défaut `in_person` — valeurs
`in_person`/`remote`, ajoutée 2026-09-09, voir "Modalité présentiel/à
distance" plus bas) · notes · created_by · timestamps

### `treatment_session_disease_progress` — **implémenté** (2026-08-20)
Cœur du modèle de suivi de cette session : une ligne par maladie suivie
à une séance donnée, pas un statut final unique par maladie. Permet de
voir l'évolution dans le temps (lecture : toutes les lignes pour un
`disease_id` donné à travers les séances d'un même traitement, triées
par `session_date`). Couvre aussi les maladies de la catégorie
Symboles, traitées comme n'importe quelle autre catégorie (ancienne
catégorie Cauchemars retirée le 2026-08-24, voir note plus bas).

id · treatment_session_id (fk `treatment_sessions`, cascade) ·
disease_id (fk `diseases`, cascade) · outcome (enum:
cured/not_cured/percentage/ongoing), nullable · outcome_percentage
(1-99), nullable · notes · timestamps ·
unique(treatment_session_id, disease_id)

**Pré-remplissage à partir de la dernière valeur connue (2026-08-22)** :
`TreatmentSessionDialog` demandait auparavant de ressaisir
outcome/outcome_percentage/notes pour chaque maladie à chaque nouvelle
séance, même sans changement depuis la précédente.
`Treatment::latestOutcomePerDisease()` (la ligne la plus récente par
`disease_id`, toutes séances confondues) sert désormais aussi à
pré-remplir une **nouvelle** séance (`TreatmentResource::
latest_known_outcomes`, exposé uniquement quand `sessions` est chargé) —
uniquement au moment de créer une nouvelle séance, jamais en édition
d'une séance existante (ses propres valeurs l'emportent toujours). Un
badge "Reprise de la dernière séance" indique quand une valeur vient de
ce pré-remplissage plutôt que d'une saisie du praticien, et disparaît
dès que le champ correspondant est modifié.

### `treatment_session_care_items` (pivot) — **implémenté** (2026-08-20)
treatment_session_id (fk) · care_item_id (fk `care_items`) —
clé composite. Quels soins concrets (voir catalogue ci-dessous) ont été
utilisés à une séance donnée.

**Alimenté aussi depuis le wizard Treatment (2026-08-23)** — le 4e step
du wizard ("Soins — 1ère séance") capture les soins de la toute première
séance implicite créée à la confirmation (voir "Domaine Treatment" dans
`CLAUDE.md` pour le mécanisme de séance implicite). Les soins restent
100% par séance (option B retenue explicitement, pas de protocole/plan
au niveau du traitement) — ce step ne fait qu'ajouter un deuxième point
d'entrée vers ce même pivot, pas une nouvelle notion de donnée.

### `treatment_session_measurements` — **implémenté** (2026-08-28)
Mesures libres par séance (tension artérielle, glycémie, poids,
température, fréquence cardiaque...), même schéma d'upsert que
`treatment_session_disease_progress` (une ligne par type de mesure par
séance, pas un historique séparé). Le type de mesure n'est **pas**
codé en dur — il pointe vers `enum_options` (`enum_type =
'session_measurement_type'`), sur le même principe que
`patients.religion_option_id` : un admin ajoute/désactive un type de
mesure depuis l'écran `EnumOptions` existant, sans migration ni
déploiement. `EnumOption.properties.unit` sert de valeur par défaut
pré-remplie dans le formulaire de séance (modifiable au cas par cas,
donc dupliquée sur la ligne elle-même plutôt que toujours résolue
depuis le type) ; `properties.placeholder` (ex. "12/8" pour la tension)
guide la saisie sans la contraindre.

id · treatment_session_id (fk `treatment_sessions`, cascade) ·
measurement_type_option_id (fk `enum_options`, cascade) · value
(string — pas numeric, pour couvrir aussi bien "12/8" que "0.95") ·
unit, nullable · notes, nullable · timestamps ·
unique(treatment_session_id, measurement_type_option_id)

Cinq types seedés par défaut (`SessionMeasurementTypesSeeder`) :
tension artérielle (mmHg), glycémie (g/L), poids (kg), température
(°C), fréquence cardiaque (bpm) — liste de départ, à étendre/corriger
depuis l'admin plutôt qu'en éditant le seeder plus tard (même
convention que `patient.religion`).

### `care_categories` / `care_items` — **implémenté** (2026-08-20)
Catalogue de soins dynamique à 2 niveaux, hand-roll sur le modèle exact
de `disease_categories`/`diseases` (décision : la
hiérarchie auto-référencée d'`EnumOption` — `parent_id` — n'a jamais
d'usage réel dans ce projet, voir `CLAUDE.md` "Wizard Treatment..." —
pas construit dessus).

**Catalogue réorganisé le 2026-08-24** — les 4 catégories placeholder
d'origine (Pommade, Bain, Encens, Tisane, jamais de contenu réel) ont
été retirées, remplacées par 2 catégories à contenu réel fourni par
l'utilisateur : **Générale** (8 items — les grands types de soins de la
pratique : Lecture, Eau/Feuille coranisée à diluer, Huile/pommade,
Encens, Tisane, Captage, Psychothérapie, Prière de malédiction) et
**Autres soins et produits** (37 items — catalogue plat de produits/eaux/
huiles/encens spécifiques). Le contenu source groupait visuellement ce
second catalogue par sous-thème (eaux, huiles, encens...), mais
`care_categories`/`care_items` est une hiérarchie fixe à 2 niveaux —
seedé en une seule catégorie plate plutôt que d'introduire un 3e niveau,
confirmé avec l'utilisateur avant seeding.

**Dé-doublonnage le 2026-08-25** : 4 items retirés d'"Autres soins et
produits" car redondants avec "Générale" — "Eau coranisée" (doublon
d'"Eau / Feuille coranisée à diluer"), "Huile" et "Pommade" (doublons
d'"Huile / pommade"), "Lecture de groupe sur patient" (retiré sans
report ailleurs, sur demande explicite). "Lecture individuelle sur
patient" renommé en "Lecture individuelle". Codes renumérotés en
continu après retrait (41 → 37 items) — aucun autre consommateur ne
référence ces codes de façon stable, renumérotation sans risque.
Catégories restantes après réorganisation : Générale, Autres soins et
produits, Verset à ajouter
(46 items — un verset coranique par symbole de la catégorie "Symboles",
label au format "S<sourate> v<verset(s)> (Symbole)", précision "à partir
de"/"jusqu'à" gardée avec le mot arabe source quand la citation est
partielle — détail dans le docblock de `CareCategorySeeder.php`),
Ventouses (71 items, zones du corps).

✅ **CRUD admin implémenté (2026-08-21)** — `CareCategoryController`/
`CareItemController` (super_admin uniquement), pages Inertia
`Admin/CareCategories/Index.vue`/`Admin/CareItems/Index.vue`. Permet de
corriger le contenu placeholder directement en admin dès qu'une vraie
source est fournie, sans repasser par le seeder. `care_items.code`
auto-suggéré mais éditable (`CareItemCodeGenerator::suggestNext()`, `GET
admin/care-items/next-code?category_id=X`) ; `care_categories.code`
reste un slug libre saisi à la main (pas de générateur, même
raisonnement que `zones.code`). Resources d'admin séparées
(`CareCategoryAdminResource`/`CareItemAdminResource`) des Resources en
lecture seule existantes.

`care_categories` : id · code (unique) · label (translatable)
· order · active · timestamps

`care_items` : id · care_category_id (fk, cascade) · code
(unique par catégorie) · label (translatable) · description
(translatable, nullable) · order · active · timestamps

⚠️ **Note "Symboles"** (remplace l'ancienne note "cauchemars", catégorie
retirée le 2026-08-24) : la `DiseaseCategory` `code=0` (`type = SYMBOL`)
est seedée avec 69 maladies (contenu réel fourni par l'utilisateur, pas
un placeholder) et traitée exactement comme les autres catégories dans
`treatment_session_disease_progress` — aucune distinction spéciale de
suivi de statut.

⚠️ **Hors périmètre, explicitement reporté** : lien entre le catalogue
de soins et le stock (`Catalog.Product` — un item comme "Verset" n'a ni
stock ni prix, contrairement à une pommade, donc ce lien ne concernera
qu'une partie des catégories le jour où il sera construit) ; lien vers
la facturation/paiement patient (`Billing`).

### Documents patient (2026-08-28, `spatie/laravel-medialibrary`)

Premier usage réel du package dans ce projet (déjà en dépendance,
migration `media` déjà présente, mais aucun modèle ne portait
`HasMedia` avant cette session). `Patient` (`app/Domains/Patients/Models/Patient.php`)
implémente `HasMedia`/`InteractsWithMedia`, trois collections :
`identity` (pièce d'identité, `singleFile()` — un nouvel upload
remplace l'ancien plutôt que de s'accumuler), `medical` (documents
médicaux, multiples), `other` (documents libres, multiples). Mimes
acceptés : `image/jpeg`, `image/png`, `application/pdf` — **HEIC pas
encore accepté**, reporté (Imagick sur cet environnement lit HEIC de
façon non fiable sans `libheif`, jamais vérifié réellement).

**Disque `local` (privé), jamais `public`** — ce sont des documents
sensibles (identité, dossier médical). Aucune URL directe ne les sert :
téléchargement et miniature passent par deux routes authentifiées
dédiées (`admin.patients.documents.show`/`admin.patients.documents.thumb`),
gate `PatientPolicy::view`/`update` selon l'action — mêmes règles de
scoping centre que le reste du dossier patient, pas de mécanisme
spécifique aux documents.

**Fusion automatique en PDF dès 2+ fichiers uploadés d'un coup sur
`identity`/`medical`** — un praticien qui photographie plusieurs pages
d'un même document avec son téléphone obtient un seul fichier attaché,
pas un par photo. `MergeImagesIntoPdfAction`
(`app/Domains/Patients/Services/`) : chaque fichier du lot est lu par
Imagick, un PDF déjà présent dans le lot voit ses pages insérées
telles quelles (pas re-rasterisées). `other` ne fusionne jamais (tous
les items n'y sont pas forcément liés les uns aux autres), et un
upload d'un seul fichier ne fusionne jamais non plus (rien à
combiner), quelle que soit la collection.

**Miniature (`thumb`, 240×240) générée pour les trois collections**,
y compris sur un PDF (`Pdf` est déjà dans les `image_generators` par
défaut du package) — nécessite deux prérequis non actifs par défaut
sur cet environnement, vérifiés et corrigés en session, pas supposés :
- `IMAGE_DRIVER=imagick` dans `.env`/`phpunit.xml` (défaut du package :
  `gd`, qui ne sait pas lire un PDF — sans ce réglage, la conversion
  `thumb` échoue silencieusement sur `identity`/`medical` fusionnés).
- `spatie/pdf-to-image` ajouté explicitement à `composer.json` (le
  package le liste en dépendance *suggérée*, pas installée par défaut —
  sans lui, `requirementsAreInstalled()` du générateur PDF de Media
  Library retourne `false` et saute la conversion sans erreur visible).

Requiert aussi, sur l'hôte (documenté ici, pas dans un script
d'installation — cohérent avec le reste du projet qui n'automatise pas
le provisioning) : extension PHP `imagick` (`pecl install imagick`,
nécessite `imagemagick` + `pkg-config` sur la machine), et Ghostscript
(`gs`, utilisé par `spatie/pdf-to-image` pour rasteriser un PDF).

**`Conversion::nonQueued()` appelé avant `width()`/`height()`**, pas
après — piège Larastan rencontré en session : `Conversion` porte un
docblock `@mixin ImageDriver`, et Larastan résout le type de retour de
`width()`/`height()` (magiques, via `__call()`, qui retournent toujours
`Conversion` à l'exécution) sur le type déclaré par le mixin
(`ImageDriver::width(): static`) plutôt que sur le comportement réel —
`nonQueued()` (une vraie méthode de `Conversion`) devient alors
introuvable si elle est appelée en dernier. Appeler la seule méthode
réelle de la chaîne en premier contourne le problème sans avoir besoin
d'ignorer l'erreur.

⚠️ **Test rencontré, pas un bug applicatif** : `UploadedFile::fake()->image()`
génère par défaut un JPEG 10×10 — Ghostscript échoue à rasteriser une
page construite depuis une image aussi minuscule à l'intérieur d'un
PDF ("Page drawing error... Could not draw this page at all"),
reproduit isolément en dehors de Laravel. Les tests qui exercent la
fusion multi-image doivent donc passer une taille réaliste
(`UploadedFile::fake()->image('x.jpg', 800, 600)`) — une vraie photo
uploadée depuis un téléphone n'est jamais 10×10, donc ce n'est pas un
vrai défaut à corriger côté production.

#### Addendum (2026-08-28, suite immédiate) — lien séance, disponibilité précoce

Trois ajustements demandés juste après la première implémentation
ci-dessus :

**Documents médicaux liés à une séance via `custom_properties`, pas une
nouvelle collection ni un pivot** — `medical` reste une seule
collection globale sur `Patient` (un seul endroit de vérité, jamais
dupliquée par séance). `PatientDocumentController::store()` accepte un
`treatment_session_id` optionnel (`StorePatientDocumentRequest`, validé
comme appartenant à une séance d'un traitement de **ce** patient —
`Rule::exists('treatment_sessions', 'id')->where(fn ($q) => $q->whereIn('treatment_id', $patient->treatments()->select('id')))`,
sinon un id de séance forgé appartenant à un autre patient pourrait
autrement taguer un document sur la mauvaise séance). Stocké via
`FileAdder::withCustomProperties(['treatment_session_id' => ...])`,
exposé par `PatientDocumentResource.treatment_session_id`. Uploadable
depuis deux points d'entrée vers le même endpoint : l'onglet Documents
du dossier patient (`PatientDocumentsTab.vue`, jamais de
`treatment_session_id`) et un nouvel onglet "Documents" dans
`TreatmentSessionDialog.vue` (toujours avec `treatment_session_id`,
voir plus bas). ~~Le document reste consultable uniquement depuis
l'onglet Documents du dossier patient — `TreatmentSessionDialog` ne
liste pas les documents déjà liés à la séance~~ — **revu dans l'addendum
du 2026-08-28 (deuxième suite) ci-dessous**, `TreatmentSessionDialog`
liste maintenant ces documents.

**`TreatmentSessionDialog.vue` — upload désactivé pour une séance pas
encore enregistrée** — contrairement à `Patient`/`Treatment`
(wizard résilient avec autosave), une `TreatmentSession` est un CRUD
simple en un seul submit, sans id avant le premier `save()` réussi. Le
nouvel onglet "Documents" du dialog affiche l'uploader seulement si
`props.session !== null` (édition d'une séance existante) ; pour une
nouvelle séance, un message ("Enregistrez la séance pour pouvoir y
attacher un document médical.") remplace l'uploader — décision
explicite (alternative écartée : auto-save silencieux de la séance au
premier fichier choisi, jugée trop surprenante).

**Onglet Documents disponible dès le premier `storeDraft()`, pas
seulement après confirmation du patient** — jusqu'ici, `Patients/Form.vue`
n'affichait `AppTabs` (et donc tous les onglets) que si `props.patient`
était chargé, ce qui n'arrive **jamais** pendant toute la session
`/admin/patients/create` (Inertia ne recharge pas cette page après
`storeDraft()` — seul `serverId`, interne à `useResilientForm`, connaît
l'id du patient fraîchement créé). Nouveau `computed effectivePatientId`
(`patient?.id ?? serverId.value`) pilote maintenant l'affichage de
`AppTabs` — dès que le tout premier `storeDraft()` réussit (~50ms après
la première frappe), les 4 onglets apparaissent, et `PatientDocumentsTab`
reçoit `effectivePatientId` plutôt que `patient.id`. "Traitement en
cours"/"Historique" restent inchangés dans leur fonctionnement (décision
explicite : pas de masquage supplémentaire tant que le patient n'est pas
confirmé) mais gagnent un garde `v-if="patient"` avec un message
("Confirmez d'abord les informations du patient...") plutôt qu'un crash
sur `props.patient!.id` — ces deux onglets n'avaient jamais été exercés
sans un `patient` réellement chargé avant ce changement, l'assertion de
non-nullité y était jusqu'ici toujours vraie en pratique.

#### Addendum (2026-08-28, deuxième suite) — nom lisible, documents liés visibles dans la séance

Deux retours utilisateur supplémentaires.

**Nom affiché lisible pour un PDF fusionné** — `usingFileName()`
continue de fixer un nom de fichier technique et unique côté disque
(`merged-2026-08-28-154026.pdf`, ne collisionne jamais), mais
`Media::$name` (ce qu'expose `PatientDocumentResource.name`, affiché
à l'écran) est maintenant fixé séparément via `usingName()` :
`"Pièce d'identité du 28 août 2026"` / `"Documents médicaux du 28 août
2026"` (`now()->translatedFormat('d F Y')`, locale Carbon déjà `fr` via
`APP_LOCALE`). **Portée volontairement limitée au cas fusionné** —
décision explicite : un upload simple (un seul fichier) garde le nom
original du fichier tel quel (déjà lisible, ex. `photo_id.jpg`), pas
remplacé par un nom uniforme.

**Documents médicaux liés à une séance affichés dans son dialog** —
revient sur la décision "upload seulement, pas de liste" actée dans
l'addendum précédent. `Form.vue` expose maintenant
`medicalDocumentsForSession(sessionId)` (filtre `props.documents.medical`
sur `treatment_session_id`), passé à `TreatmentSessionDialog` via une
nouvelle prop `medicalDocuments` — affichés en lecture seule (miniature/
nom/bouton télécharger) au-dessus de l'uploader dans l'onglet
"Documents" du dialog. Toujours vide pour une nouvelle séance (pas
d'id). Suppression/remplacement restent réservés à l'onglet Documents
du dossier patient — ce dialog reste un point de consultation, pas un
deuxième endroit de gestion.

##### Vérification (pour de vrai, pas seulement les tests automatisés)

275 tests Pest (2 assertions ajoutées aux tests de fusion existants
plutôt que dupliquées — nom lisible sur `identity`/`medical`, zéro
nouveau test créé, zéro régression), 47 tests Vitest inchangés
(aucun composant n'avait de test unitaire sur ce comportement précis),
`pint --test` clean, Larastan niveau 5 clean, build Vite client+SSR OK,
`vue-tsc --noEmit` clean.

**Vérification navigateur réelle (Playwright headless, scratchpad de
session)** : upload de 2 photos dans "Documents médicaux" → carte
affiche "Documents médicaux du 28 août 2026" (confirmé : aucune
occurrence de "merged-" dans le texte affiché) ; upload d'un document
depuis l'onglet "Documents" du dialog de séance → **réouverture du
dialog** (pas seulement le même montage) → document visible dans la
liste avec sa miniature et son nom original, **vérifié en base**
(`custom_properties.treatment_session_id` correct, `name` du PDF
fusionné correctement formaté). Zéro erreur console. Données de test
supprimées, mot de passe seed remis à une valeur aléatoire — un
résidu de media (patient id 7, créé plus tôt dans cette même session
avant l'adoption du préfixe "Verif*" pour les données de test)
identifié et nettoyé au passage ; le patient "Bech Kadr" (id 5)
repéré lors de l'addendum précédent reste volontairement intact
(toujours pas de certitude que ce soit une donnée de test).

#### Addendum (2026-08-28, troisième suite) — retrait temporaire de l'onglet Documents côté séance

Retour utilisateur : trop tôt pour exposer l'upload/la liste de
documents médicaux directement depuis `TreatmentSessionDialog.vue` —
pas encore clair comment bien l'organiser vis-à-vis du reste du
dossier patient. Demande explicite : retirer l'affichage sans retirer
l'implémentation.

**`sessionTabs` ne liste plus l'entrée Documents** — `AppTabs` (qui
génère ses `v-window-item` en bouclant sur le tableau `tabs` qu'on lui
passe) ne monte donc plus jamais le `<template #documents>` du dialog.
Tout le reste (template, refs, `uploadMedicalDocuments()`, prop
`medicalDocuments`, `Form.vue`'s `medicalDocumentsForSession()`) reste
en place à l'identique — un simple ré-ajout de l'entrée à `sessionTabs`
suffira à réactiver, dès qu'une approche d'organisation sera tranchée.
Comportement observable : upload de document médical redevient
exclusivement depuis l'onglet Documents du dossier patient.

### Consentement patient (2026-08-28, `consent_templates` / `consents`)

Contrairement aux "documents patient" ci-dessus (Media Library seule,
aucun modèle dédié — `Patient` porte directement `HasMedia`),
le consentement a besoin de données relationnelles interrogeables (qui
a consenti, à quelle version, quand) — d'où deux vraies tables/modèles
Eloquent plutôt qu'une simple collection média de plus.

**`consent_templates`** : `type` (`treatment`/`data_privacy`/
`image_rights`, string libre pas un enum PHP — trois valeurs connues
mais pas de raison de figer un type PHP pour ça), `version`
(`unsignedInteger`), `title`, `content` (`longText`, le texte présenté
au patient), `is_active` (bool). Unique sur `(type, version)`. **Un
seul `is_active = true` par `type` à la fois, appliqué en code
(`ConsentTemplateController`), pas par contrainte SQL** — décision
actée avec l'utilisateur (option choisie explicitement) : `store()` ne
crée jamais que la toute première version d'un type (rejeté par
validation si ce type a déjà une version active) ; `update()` est le
seul chemin qui fait évoluer un type existant — il ne modifie **jamais**
la ligne en place, il désactive l'ancienne et crée
`version = ancienne + 1, is_active = true` dans une transaction DB (les
deux écritures ensemble, pour qu'un type ne soit jamais brièvement sans
version active).

**`consents`** : `patient_id` (cascade delete), `type` (string, directement
sur `Consent` — voir addendum ci-dessous, pas résolu via le template),
`source` (`digital`/`uploaded`, voir addendum), `consent_template_id`
(nullable, `restrictOnDelete` — un template déjà référencé par un
consentement ne peut pas être supprimé, cohérent avec le fait qu'aucune
route `destroy()` n'existe d'ailleurs sur `ConsentTemplateController`),
`version` (nullable, copie de `consent_templates.version` au moment du
recueil), `content_snapshot` (`longText` nullable, copie figée du texte
accepté — **indépendante** d'une édition ultérieure du template, c'est
le point central de cette colonne pour une source `digital` : un texte
déjà signé ne doit jamais changer rétroactivement même si `update()`
crée une nouvelle version), `signer_name`, `signature_svg` (`longText`
nullable — en pratique une data URL PNG du tracé canvas, pas du SVG
vectoriel malgré le nom de colonne repris tel quel du prompt initial),
`accepted_at`, `accepted_by` (FK `users`), `ip_address` (nullable). Un
seul point d'écriture (deux méthodes, un seul modèle touché) :
`RecordPatientConsentAction` (`app/Domains/Patients/Services/`) — voir
addendum pour le détail des deux chemins `digital()`/`uploaded()`.

**`Consent implements HasMedia`** — collection unique `document`
(`singleFile()`, disque `local` privé, même raisonnement que
`Patient`'s collections : un consentement signé est au moins aussi
sensible qu'une pièce d'identité). Téléchargement via une route
authentifiée dédiée (`admin.patients.consents.show`), jamais d'URL
publique directe — même pattern que `PatientDocumentController`,
y compris le garde-fou `abort_unless($consent->patient_id ===
$patient->id, 404)` puisque `{consent}` n'est pas un scoped route-model
binding.

**dompdf, pas `spatie/browsershot`** — demande explicite de
l'utilisateur en cours de session (le prompt initial supposait
`browsershot` "déjà installé et utilisé", ce qui s'est révélé faux à la
vérification : présent dans `composer.json` mais aucun code de
génération PDF n'existait nulle part dans le projet avant cette
session). `barryvdh/laravel-dompdf` `^3.1` (v3.1.2, dernière stable)
ajouté ; `spatie/browsershot` reste dans `composer.json`, non retiré
(décision explicite de l'utilisateur — hors périmètre de cette
session), toujours inutilisé par aucun code. **Premier template Blade
PDF du projet** (`resources/views/pdf/`, dossier qui n'existait pas
avant) — pas de config `dompdf` publiée (les valeurs par défaut du
package suffisent, rien de spécifique au projet à surcharger pour
l'instant).

⚠️ **Piège d'environnement rencontré, pas un bug de code** : après
`composer require`, le cache `bootstrap/cache/packages.php` (généré
lors d'une session précédente, avant l'installation de dompdf) ne
listait pas le nouveau package — `Target class [dompdf.wrapper] does
not exist` au premier test, jusqu'à `php artisan package:discover`. À
revérifier après tout `composer require` d'un package Laravel dans cet
environnement si un service fraîchement installé n'est "pas trouvé"
alors qu'il est bien dans `vendor/`.

**Page admin `/admin/consent-templates` construite en plus de ce que le
prompt initial listait explicitement** — le prompt ne décrivait que le
contrôleur backend (`ConsentTemplateController`), pas de page Vue.
Sans elle, la route pointait vers une 404 et aucun consentement n'aurait
jamais pu être recueilli, faute de template actif configurable —
question posée et tranchée avec l'utilisateur avant de construire.
Suit le pattern déjà en place pour les CRUD référentiels
(`EnumOptions`/`Centers` : liste + dialog de création + dialog
d'édition), `ConsentTemplatePolicy` calquée sur `CenterPolicy`
(`super_admin` **et** `admin`, pas `super_admin` seul comme
`EnumOptionPolicy` — pattern le plus récent du projet pour une
référence globale, voir "Domaine Auth" plus haut). Lien de nav dans le
même groupe `isSuperAdmin || isAdmin` que "Utilisateurs"/"Centres".

**Onglet "Consentement" dans le dossier patient** — 4e onglet, entre
"Documents" et "Historique" (ordre non spécifié explicitement par le
prompt, choisi par cohérence avec la convention déjà en place de
toujours faire précéder "Historique", l'onglet terminal). Nouveau
composant `Components/Patients/PatientConsentsTab.vue` : une `AppCard`
par type, badge "À jour"/"À renouveler" (comparaison
`consent.template_version === template.version` — pas
`consent.version`, qui reste la version au moment du recueil,
immuable), dialog de recueil (texte du template, nom du signataire
pré-rempli avec le nom du patient, `AppSignaturePad`, case à cocher
obligatoire côté serveur comme côté client).

**`AppSignaturePad.vue` (nouveau wrapper `Components/App/`)** — canvas
HTML natif (`pointerdown`/`pointermove`/`pointerup`, pas de librairie
tierce), `v-model` en data URL PNG (`canvas.toDataURL()`), bouton
"Effacer". Premier wrapper de signature du projet, pas de précédent à
suivre au-delà des conventions générales `App*` (props/emits typés,
pas de logique métier).

#### Addendum (2026-08-29) — deux sources de consentement : `digital` / `uploaded`

Retour utilisateur : tous les consentements ne se recueillent pas
électroniquement — un praticien peut avoir un document déjà signé sur
papier (formulaire papier existant, patient qui préfère signer à la
main) à importer directement plutôt que refaire une signature
électronique. Choix libre à chaque recueil, pas une config par
centre/pays (over-engineering pour un besoin "au cas par cas selon le
praticien").

**`consents.type` déplacé directement sur `Consent`, `source` ajoutée**
— avant cet addendum, `type` n'existait que sur `consent_templates`,
résolu via `$consent->template->type`. Un consentement `uploaded` n'a
justement pas toujours de template (voir plus bas), donc `type` doit
vivre sur `Consent` lui-même, **toujours requis quelle que soit la
source** — c'est ce qui garde le consentement classable dans la bonne
carte de l'onglet Consentement, peu importe comment il a été recueilli.
`source` (`digital`/`uploaded`, string libre, même raisonnement que
`type` sur `consent_templates` — deux valeurs connues, pas de PHP enum).

**`consent_template_id`/`version`/`content_snapshot` deviennent
nullables** — seul un consentement `digital` en a besoin (signature
contre le texte d'un template actif, snapshot figé de ce texte). Un
consentement `uploaded` n'a structurellement rien à y mettre : le papier
importé ne correspond pas forcément mot pour mot à une version précise
d'un template — pas de tentative de le faire correspondre a posteriori.

**`RecordPatientConsentAction` scindée en deux méthodes publiques,
`digital()` et `uploaded()`, plutôt qu'un seul `__invoke()`** — même
principe déjà en place ailleurs dans ce domaine (un seul point
d'écriture pour une même notion de donnée, voir `syncDiseases()` sur
`TreatmentController`) mais les deux chemins sont trop différents pour
un seul corps de méthode avec des `if` internes : `digital()` charge le
template actif (abort 422 si aucun), crée la ligne, génère le PDF via
dompdf et l'attache ; `uploaded()` ne cherche aucun template, crée la
ligne avec `accepted_at` fourni par l'appelant (pas `now()` — voir plus
bas), et attache directement le(s) fichier(s) uploadé(s) comme media —
**aucune génération PDF** dans ce chemin, le papier scanné/photographié
*est* déjà le document final.

**`uploaded()` réutilise `MergeImagesIntoPdfAction` telle quelle** —
même service déjà utilisé par `PatientDocumentController` pour fusionner
plusieurs photos d'un même document en un seul PDF (un praticien qui
photographie 2 pages d'un formulaire papier obtient un seul fichier
attaché, pas un par photo). Aucune logique de fusion dupliquée : un
seul fichier s'attache tel quel, plusieurs fichiers passent par
`MergeImagesIntoPdfAction` exactement comme pour les documents patient.
Mêmes contraintes de validation que `StorePatientDocumentRequest`
(`jpg,jpeg,png,pdf`, 20 Mo max par fichier, 10 fichiers max) — reprises
telles quelles dans `StorePatientConsentRequest` plutôt que factorisées
dans une règle partagée (deux `FormRequest` différents, pas assez de
duplication réelle pour justifier une abstraction commune).

**`accepted_at` : `now()` pour `digital`, saisi par l'utilisateur pour
`uploaded`** — décision explicite : la signature électronique se fait
dans l'instant (pas de date "antérieure" à capturer), mais un document
papier importé a une vraie date de signature, potentiellement bien
avant l'import dans le système — c'est cette date-là qui donne sa
valeur légale/traçable au consentement, pas la date d'upload.
`StorePatientConsentRequest` : `accepted_at` requis uniquement si
`source = uploaded` (`Rule::requiredIf`), `before_or_equal:today` (une
signature ne peut pas dater du futur). Pour `digital`, le champ n'est
ni demandé ni lu — `RecordPatientConsentAction::digital()` continue de
poser `now()` en interne comme avant cet addendum.

**Frontend : dialog à deux étapes, pas deux dialogs séparés** —
`PatientConsentsTab.vue` garde un seul `AppDialog` par carte de type ;
un `ref<ConsentSource | null>` pilote l'étape affichée (`null` = choix
initial entre deux `AppCard clickable` "Signature électronique"/
"Document déjà signé", puis le formulaire correspondant). Bouton
"Retour" pour revenir au choix initial sans fermer le dialog. Le bouton
"Recueillir le consentement" de la carte n'est **plus** désactivé
quand aucun template actif n'existe pour ce type (avant cet addendum,
il l'était) — un consentement `uploaded` reste possible sans aucun
template ; c'est uniquement l'option "Signature électronique", une fois
choisie à l'étape 2, qui affiche un message d'erreur si aucun template
actif n'existe pour ce type précis.

**Badge "À jour"/"À renouveler" : toujours "à jour" pour un consentement
`uploaded`** — la comparaison de version (`consent.template_version ===
template.version`) n'a de sens que pour `digital`. Un `uploaded` n'a pas
de `template_version` (toujours `null`), donc `isUpToDate()` retourne
directement `true` pour cette source plutôt que de comparer des `null`.
Un second chip ("Signature électronique"/"Document importé") affiche la
source à côté du badge de fraîcheur, pour que les deux notions restent
visuellement distinctes.

### Import en masse — `import_batches` / `import_rows` (2026-11-18, `feature/bulk-import`)

Un lot = un classeur déposé pour **un** centre. Rien n'arrive dans
`patients`/`treatments`/`treatment_sessions` avant l'intégration.

**`import_batches`** : `center_id`, `created_by` (auteur du dépôt),
`status` (string, pas `spatie/laravel-model-status` — aucun historique
utile au-delà des dates ci-dessous) : `analyzed` (à finaliser),
`pending_review` (envoyé au manager), `rejected`, `imported`, `undone`.
`original_name`, `layout` (JSON : titre réel de chaque feuille et lettre
de colonne de chaque champ — sert au fichier annoté — plus
`file_errors`/`file_warnings`), `summary` (JSON : compteurs de la
dernière analyse), `reviewed_by`/`reviewed_at`/`rejection_reason`,
`imported_by`/`imported_at`, `undone_at`. Fichier d'origine en média
(`source`, disque `local` privé).

**`import_rows`** : une ligne de tableur. `sheet`
(`patients`/`treatments`/`sessions`), `row_number` (numéro réel dans le
fichier, en-tête compris), `reference`, `raw` (valeurs lues par champ),
`data` (valeurs normalisées : ids, dates Y-m-d, décision effective…),
`errors`/`warnings` (JSON `[{field, key, params}]` — **clés de
traduction, pas de texte**, rendues dans la langue du lecteur par
`ImportMessages`), `duplicate_patient_id` (doublon probable dans le
centre), `decision` (`create`/`skip`/`link`, choisie par l'utilisateur
pour un doublon), `created_id` (ce que la ligne est devenue).

**`import_batch_id`** (nullable, `nullOnDelete`) sur `patients`,
`treatments`, `treatment_sessions` : traçabilité et annulation.

Règles appliquées par `ImportAnalyzer` (mêmes règles que l'interface,
une fiche à la fois) : champs obligatoires de `ConfirmPatientRequest` ;
un seul traitement en cours par patient (fichier + base) ; une séance
ne suit que des maladies de son traitement ; un traitement clôturé a un
motif, sauf si toutes ses maladies suivies sont résolues dans ses
séances (un **pourcentage** compte comme résultat final, comme dans
`Treatment::hasUnresolvedDiseases()`) ; séance non antérieure au début
du traitement ; dates non futures. Doublon probable = même téléphone
(8 derniers chiffres) **et** même nom **et** même prénom — le prénom est
indispensable, des proches partagent souvent téléphone et nom de
famille (cas réel repéré sur les données démo).

Codes saisis dans le fichier : praticien = `full_code` (7 chiffres) ou
`matricule` (3 chiffres, praticiens du centre seulement) ; maladie =
`code` ; soin = `<code catégorie>-<code soin>` (ex. `general-001`) car
les codes de soin se répètent d'une catégorie à l'autre (46 doublons
dans le référentiel) ; patient existant = `patient_number` (4 chiffres)
ou numéro complet affiché (8 chiffres).

`Treatment::latestOutcomePerDisease()` départage maintenant les lignes
de suivi au même `created_at` par `id` décroissant : un import écrit tout
un historique dans la même seconde, l'insertion la plus récente est le
dernier état (l'import insère les séances par date croissante).

---

## 4. Scheduling — **implémenté** (2026-09-07, `feature/appointments-scheduling`)

Premier vrai usage du domaine `Scheduling` (jusque-là uniquement des
`.gitkeep`). Le schéma effectivement construit diffère de l'esquisse de
conception initiale ci-dessous (conservée en historique par honnêteté,
mais plus l'état réel) : pas de préfixe `scheduling_` sur les tables
(suit la même révision déjà actée pour Patients — voir "Renommage des
tables Patients" plus haut — le préfixe par domaine ne se justifie que
s'il y a un vrai risque de collision de nom, qui n'existe pas ici),
statut en colonne `string` plutôt que `spatie/laravel-model-status`
(même choix que `patients_treatments.outcome`/`closure_reason` — peu de
valeurs, pas besoin d'historique de statut), et pas de notion de
"tournée" (`campaigns`) dans ce premier lot — hors périmètre du prompt
qui a servi de base à cette session, à construire plus tard si le
besoin de RDV de tournée partagés se confirme (le schéma actuel n'en
bloque pas l'ajout : `campaign_id` nullable pourrait être ajouté à
`appointments` sans rien casser).

### `center_operating_hours` (2026-09-29)

id · center_id (fk `centers`, cascade) · day_of_week (0 = dimanche … 6 =
samedi, même convention que `practitioner_availabilities`) · start_time ·
end_time · timestamps · index `[center_id, day_of_week]`. Même forme que
`practitioner_availabilities` : plusieurs plages par jour possibles, un
jour **sans ligne = centre fermé** (pas de valeur spéciale "closed").
Édité uniquement par remplacement intégral (`PUT
admin/centers/{center}/operating-hours`, `SyncCenterOperatingHoursAction`,
validation via le même trait `ValidatesWeeklySlots`). Accès :
super_admin/admin sur tous les centres (page Centres et page
Disponibilités avec sélecteur de centre) et manager pour son centre actif
uniquement (page Disponibilités, `CenterPolicy::manageOperatingHours`).

**Distinct des disponibilités praticien, les deux coexistent sans se
déduire l'un de l'autre** : les horaires du centre disent *quand le centre
reçoit du public* et ne servent qu'à la plage affichée par la grille de
l'agenda ; les disponibilités disent *quand ce praticien peut être
réservé* et restent la seule source d'`AvailableSlotsResolver`/de la
détection de conflit. Un RDV hors horaires du centre n'est ni bloqué ni
masqué (la grille s'élargit pour l'afficher).

### `practitioner_availabilities`

id · practitioner_id (fk `practitioners`, cascade) · day_of_week
(tinyint, 0 = dimanche … 6 = samedi, cohérent avec `Carbon::dayOfWeek`)
· start_time · end_time · timestamps. Plusieurs lignes possibles pour un
même praticien+jour (coupure méridienne : matin 8h-12h + après-midi
14h-18h) — pas de contrainte d'unicité sur `[practitioner_id,
day_of_week]`. **Pas de gestion des congés/exceptions ponctuelles**
(jours fériés, absence imprévue) dans cette V1 — horaire récurrent
uniquement, à ajouter plus tard si le besoin se confirme.

**Synchronisation en masse (2026-09-28)** : en plus du CRUD ligne par
ligne (inchangé), `PUT admin/practitioners/{practitioner}/availabilities`
(`SyncPractitionerAvailabilitiesAction`) remplace tout le planning d'un
praticien, et `PUT admin/practitioners/availabilities/bulk-sync`
(`BulkSyncPractitionerAvailabilitiesAction`) applique le même planning à
plusieurs praticiens (tout ou rien, une transaction englobante).
Stratégie = **remplacement intégral** (delete + recreate en
transaction), pas un diff ligne par ligne — sûr parce qu'aucune clé
étrangère ne pointe vers `practitioner_availabilities.id`
(`AvailableSlotsResolver`/`appointments` interrogent par
`practitioner_id` + `day_of_week`, jamais par id). Aucune notion de
gabarit/groupe en base : chaque praticien reçoit ses propres lignes
indépendantes, modifiables individuellement ensuite. Les plages qui se
chevauchent le même jour sont rejetées à la validation (trait
`ValidatesWeeklySlots`, partagé par les deux FormRequests) ; des plages
jointives (12h-14h puis 14h-18h) restent acceptées.

### `appointments`

id · center_id (fk) · practitioner_id (fk) · patient_id (fk) ·
treatment_id (fk, nullable — un RDV peut exister avec ou sans traitement
en cours) · treatment_session_id (fk, nullable, **unique** — renseigné
uniquement à la conversion, voir plus bas, jamais à la création) ·
starts_at (datetime) · duration_minutes · status (string(20), défaut
`scheduled` — valeurs `scheduled`/`confirmed`/`completed`/`cancelled`/
`no_show`) · modality (string(20), défaut `in_person` — valeurs
`in_person`/`remote`, ajoutée 2026-09-09, voir "Modalité présentiel/à
distance" plus bas) · meeting_link, nullable (lien/contact de visio,
pertinent seulement si `modality = remote` mais jamais imposé — le
praticien peut le renseigner plus tard) · reason, nullable ·
cancellation_reason, nullable · created_by (fk `users`) · timestamps.
Index `[practitioner_id, starts_at]` (détection de conflit) et
`[center_id, starts_at]` (vue agenda par centre).
`reminder_sent_at` (timestamp, nullable — ajouté 2026-09-29, voir
"Rappels programmés" ci-dessous).

### Rappels programmés — **implémenté** (2026-09-29,
`feature/appointment-reminders`)

Commande `appointments:send-reminders`
(`App\Domains\Scheduling\Console\Commands\SendAppointmentReminders`),
planifiée toutes les 15 min dans `bootstrap/app.php` (`withSchedule`,
commande enregistrée via `withCommands` — pas d'auto-discovery hors
`app/Console`). Cible les RDV `scheduled`/`confirmed` avec
`now() < starts_at <= now() + APPOINTMENT_REMINDER_HOURS_BEFORE` (config
`scheduling.appointment_reminder_hours_before`, défaut 24, valeur globale
V1) et `reminder_sent_at` nul. Envoie un e-mail on-demand au patient
(`PatientAppointmentReminderNotification`, seulement si `email`
renseigné — pas de SMS en V1) et une notification `database` au
praticien (`AppointmentReminderNotification`).
- `reminder_sent_at` = **verrou d'idempotence** (pas de table de log) :
  posé seulement si tout l'envoi a réussi ; un échec (`report()`) laisse
  `null` → retenté au passage suivant tant que le RDV n'est pas passé.
- Remis à `null` par `AppointmentController::update()` si `starts_at`
  change (le rappel envoyé visait l'ancien horaire).
- Synchrone (pas de `ShouldQueue`), cohérent avec `QUEUE_CONNECTION=sync`.
- **Prérequis infra** : cron serveur
  `* * * * * php artisan schedule:run >> /dev/null 2>&1` — sans lui,
  rien ne s'exécute.

### Modalité présentiel/à distance — **implémenté** (2026-09-09,
`feature/remote-modality`)

`modality` sur `appointments`/`treatment_sessions` — même choix de
string-enum à deux valeurs déjà pratiqué pour `status`/`outcome`/
`closure_reason` ailleurs dans ce projet, pas de PHP enum. Attribut
simple, **sans aucune contrainte croisée avec les soins sélectionnés**
(`CareItem`) dans cette version — un soin qui suppose une présence
physique reste sélectionnable sur une séance/un RDV `remote` sans
validation ni avertissement. À revoir plus tard si un vrai besoin
apparaît. Options/labels/icônes centralisés dans
`resources/js/utils/modality.ts` (même pattern que `diseaseOutcome.ts`).
Sur l'agenda (`AppWeekCalendar`), un RDV `remote` porte une icône
`mdi-video` distincte sur son bloc ; `TreatmentTimeline` affiche un chip
de modalité sur chaque séance de l'historique.

### Détection de conflit — `AppointmentConflictChecker`

Chevauchement classique d'intervalles (`start_a < end_b AND end_a >
start_b`), pas un simple test d'égalité — deux créneaux qui se
chevauchent partiellement sont détectés, deux créneaux adjacents (fin de
A = début de B) ne le sont pas. Ignore les RDV `cancelled`/`no_show`.
**Portabilité sqlite** : ce projet tourne en sqlite en dev/tests (voir
`.env`/`phpunit.xml`), pas MySQL comme le suppose la conception
initiale du produit — une expression `DATE_ADD(starts_at, INTERVAL
duration_minutes MINUTE)` en SQL brut n'aurait fonctionné que sur
MySQL. La requête SQL ne fait donc que le premier narrowing (`starts_at
< fin_proposée`), la vérification complète de chevauchement (côté
`ends_at` calculé via l'accessor `Appointment::endsAt()`) se fait en PHP
sur les candidats retournés — `AppointmentConflictChecker::overlaps()`
est une méthode statique partagée, réutilisée telle quelle par
`AvailableSlotsResolver` pour que les deux services ne puissent jamais
diverger sur ce qui compte comme un chevauchement.

### `AvailableSlotsResolver`

Découpe les plages de `practitioner_availabilities` du jour demandé en
créneaux de durée fixe, retire ceux qui chevauchent un RDV déjà pris
(même logique de chevauchement que ci-dessus). Aucune disponibilité
définie pour ce jour → tableau vide (le praticien ne travaille pas ce
jour-là), pas une erreur.

### Conversion RDV → séance (pas de champ `status` géré manuellement)

Quand une séance est loguée pour un traitement via
`TreatmentSessionController::store()`, un champ optionnel
`appointment_id` dans le payload (ajouté à `StoreTreatmentSessionRequest`)
déclenche automatiquement, dans la même transaction DB que la création
de la séance : `appointment.status = 'completed'` +
`appointment.treatment_session_id = session.id`. Garde-fou
`abort_if($appointment->patient_id !== $treatment->patient_id, 403)` —
même forme que les autres vérifications de propriété déjà en place dans
ce contrôleur. **Aucune action `complete()` séparée n'existe** côté
`AppointmentController` — volontairement, pour ne jamais créer une
séance vide si le praticien abandonne le formulaire "Marquer honoré" en
cours de route (voir Front-end ci-dessous pour le flux complet,
notamment le cas où le RDV n'a pas encore de traitement associé).

### Policy/permissions

`AppointmentPolicy` (viewAny/view/create/update/cancel) et
`PractitionerAvailabilityPolicy` (viewAny/view/create/update/delete)
suivent exactement le pattern déjà en place (`before()` bypass
super_admin, `$user->can('resource.ability') &&
managesCenter($centerId)`) — voir la mémoire
`spatie-teams-super_admin-workaround` pour le contexte plus large sur
`getPermissionsTeamId()`. Permissions `appointments.viewAny/view/
create/update/cancel` ajoutées à `RolePermissions::manager()` **et**
`::practitioner()` avec la même granularité — pas de restriction "un
praticien ne voit que ses propres RDV" dans cette V1, cohérent avec le
fonctionnement actuel de `TreatmentSession` (tout praticien/manager du
centre agit sur les données du centre).

### Front-end

`AppWeekCalendar.vue` (nouveau wrapper `Components/App/`) — grille
horaire maison en CSS/flexbox, pas de librairie de calendrier tierce
(le `VCalendar` de Vuetify 4 reste labs/expérimental, mal adapté à
"cliquer sur un créneau vide pour ouvrir la réservation" — cohérent
avec la règle du projet de préférer une abstraction `App*` maison à une
dépendance de plus pour un besoin aussi spécifique). `Pages/Admin/
Scheduling/Agenda.vue` : deux modes (Jour par centre/tous praticiens,
Semaine par praticien), navigation prev/next/aujourd'hui, fetch live
des RDV via `admin.appointments.index` (JSON, pas Inertia — la
navigation entre jours/semaines ne doit pas recharger toute la page).
`Components/Scheduling/AppointmentDialog.vue` : formulaire de
réservation/reprogrammation (patient/praticien/traitement optionnel/
date/créneau/durée/motif), créneau alimenté par `admin.appointments.
available-slots`.

**"Marquer honoré" — enchaînement wizard → séance** : géré dans
`Patients/Form.vue`, pas dans `AppointmentDialog`/`Agenda.vue`. Si
`appointment.treatment_id` est `null`, ouvre d'abord
`TreatmentWizardDialog` (patient/praticien pré-remplis) ; une fois le
traitement confirmé (`@saved="onTreatmentSaved"`), ouvre automatiquement
`TreatmentSessionDialog` avec `appointment-id` posé sur la séance en
cours de création — c'est cette prop qui fait remonter `appointment_id`
dans le payload de `TreatmentSessionController::store()` et déclenche la
conversion. Si le RDV a déjà un traitement associé, saute directement à
`TreatmentSessionDialog`. Carte "Prochain rendez-vous" ajoutée dans
l'onglet "Traitement en cours" du dossier patient (`PatientController::
edit()` expose `nextAppointment`, le plus proche RDV `scheduled`/
`confirmed`, via `Patient::nextAppointment()`) — disparaît d'elle-même
une fois le RDV `completed`/`cancelled` puisque ces statuts sont exclus
de la requête.

**`AppSelect` gagne une prop `disabled`** — absente jusqu'ici (seul
`AppCheckbox` l'avait). Nécessaire pour verrouiller le champ "Patient"
d'`AppointmentDialog` quand il est pré-rempli depuis le dossier patient
(même raisonnement que le verrouillage déjà en place ailleurs dans le
projet pour un champ dont la valeur ne doit plus changer une fois le
contexte fixé).

### `AppointmentAssignedNotification`

Notification database-only (même V1 scope que
`ManagerAssignedNotification`), envoyée au praticien assigné à la
création/reprogrammation d'un RDV — `try/catch` + `report()`, jamais
bloquante sur la requête (même pattern que tous les envois de
notification déjà en place dans ce projet). Pas de rappel programmé
(J-1, etc.) — nécessiterait un scheduler/tâche planifiée, hors périmètre
de cette V1.

### Vérification (pour de vrai, pas seulement les tests automatisés)

331 tests Pest (297 existants + 34 nouveaux : `AppointmentConflictCheckerTest`,
`AvailableSlotsResolverTest`, `AppointmentControllerTest`,
`PractitionerAvailabilityControllerTest`, extension de
`TreatmentSessionControllerTest` pour la conversion, extension de
`PatientControllerTest` pour `nextAppointment` — zéro régression), `pint
--test` clean, Larastan niveau 5 clean (`--memory-limit=512M`), build
Vite client+SSR OK, `vue-tsc --noEmit` clean.

**Vérification navigateur réelle (Playwright headless, scratchpad de
session)** : golden path complet — page Agenda (vues Jour/Semaine,
sélecteurs centre/praticien, navigation prev/next/aujourd'hui) →
création d'un RDV depuis "Nouveau rendez-vous" (patient/praticien/
créneau résolu dynamiquement selon les disponibilités seedées) →
vérifié en base (pas seulement à l'écran) que le RDV est bien créé avec
le bon centre/patient/praticien/horaire → dossier patient, carte
"Prochain rendez-vous" visible et correcte → "Marquer honoré" sur un
RDV sans traitement → wizard "Nouveau traitement" s'ouvre automatiquement
→ confirmation du traitement → dialog "Nouvelle séance" s'ouvre
automatiquement, pré-rempli → sauvegarde → **vérifié en base** que le
RDV est passé à `status=completed` avec `treatment_session_id` posé sur
la séance créée. Page admin `/admin/availabilities` (CRUD simple)
vérifiée avec une vraie ligne de disponibilité. Zéro erreur console sur
tout le parcours. Un piège de script de vérification rencontré et
corrigé en cours de route (pas un bug applicatif) : le champ Date de
`AppointmentDialog` attend le format `DD/MM/YYYY` (locale `fr` de
l'app), un premier essai en `MM/DD/YYYY` a silencieusement résolu une
mauvaise date et fait apparaître "Aucune donnée disponible" sur le
sélecteur de créneau — confirmé en isolant le champ et en lisant la
valeur affichée avant de suspecter le resolver de créneaux côté
backend. Données de test (patients/praticien/RDV/disponibilité créés en
tinker et via le navigateur) supprimées, mot de passe de l'utilisateur
seed remis à une valeur aléatoire inconnue en fin de session.

### Reste à faire

- Pas de gestion des congés/exceptions ponctuelles sur
  `practitioner_availabilities` (jours fériés, absence imprévue) —
  hors périmètre V1, voir ci-dessus.
- Pas de notion de "tournée" (`campaigns`) — l'esquisse de conception
  initiale en prévoyait une, non construite dans cette session (hors
  périmètre du prompt qui a servi de base ici).
- Pas de rappel programmé (J-1) avant un RDV — nécessiterait un
  scheduler, hors périmètre V1.
- `PractitionerAvailabilityController` accessible à super_admin/admin/
  manager uniquement — pas au praticien lui-même pour auto-gérer ses
  horaires, à revoir si le besoin apparaît.
- Aucun test Vitest de composant pour `AppWeekCalendar.vue`/
  `AppointmentDialog.vue`/`Agenda.vue` — vérifiés uniquement via
  Playwright/Pest, cohérent avec l'absence de tests de composants déjà
  notée pour plusieurs wrappers de ce projet.
- Le pattern `MAX(colonne)+1`-style race condition n'existe pas ici
  (pas de numérotation auto sur ce domaine), mais le double-booking
  reste théoriquement possible entre le moment où `available-slots` est
  lu côté client et la soumission réelle (fenêtre de course classique) —
  `NoAppointmentConflict` protège la donnée en base au moment du
  `store()`/`update()` (le vrai garde-fou), l'appel `available-slots`
  n'est qu'une aide UX pour éviter une erreur évitable, pas la source de
  vérité.

---

<details>
<summary>Esquisse de conception initiale (2026-08-18, jamais construite telle quelle — voir section ci-dessus pour l'état réel)</summary>

### `scheduling_campaigns` (tournées de soin)
id · name · organizing_center_id (fk `centers`) · location_type
(enum: fixed/mobile) · address, nullable · starts_at · ends_at ·
capacity_per_slot, nullable · notes · created_by · timestamps
→ statut (planned/active/completed/cancelled) via `spatie/laravel-model-status`

### `scheduling_appointments`
id · patient_id (fk) · practitioner_id (fk) · center_id (fk) ·
campaign_id (fk, nullable — null = RDV classique en centre) ·
scheduled_at · duration_minutes · notes · created_by · timestamps
→ statut (scheduled/confirmed/completed/cancelled/no_show) via
`spatie/laravel-model-status`

</details>

---

## 5. Catalog (produits & stock)

### `catalog_product_categories`
id · name (translatable) · parent_id, nullable · order

### `catalog_products`
id · sku (unique) · barcode, nullable, unique · name (translatable) ·
product_category_id (fk) · unit_price · cost_price, nullable ·
unit (enum: piece/box/bottle...) · active · timestamps

### `catalog_stock_movements` (source de vérité — jamais de stock stocké en dur)
id · product_id (fk) · center_id (fk) · type (enum: in/out/adjustment) ·
quantity · reason (enum: purchase/sale/loss/transfer/initial) ·
reference_type/reference_id, nullable (polymorphe — lie à une facture,
un transfert...) · performed_by (fk `users`) · notes · timestamps

### `catalog_product_center_stock` (vue matérialisée / cache, recalculée par observer)
product_id (fk) · center_id (fk) · quantity_on_hand · updated_at
→ table de lecture rapide, jamais écrite directement — reconstruite
depuis `catalog_stock_movements`, unique index (product_id, center_id)

---

## 6. Billing

### `billing_invoices`
id · invoice_number (unique, généré) · patient_id (fk, nullable — vente
produit seule possible sans patient) · center_id (fk) ·
type (enum: treatment/product/mixed) · issued_at, nullable ·
due_at, nullable · total_amount (centimes) · currency · created_by ·
timestamps
→ statut (draft/issued/paid/partially_paid/cancelled) via
`spatie/laravel-model-status`

### `billing_invoice_lines`
id · invoice_id (fk) · description · quantity · unit_price · line_total
· reference_type/reference_id, nullable (polymorphe → `treatment_session_id`
ou `product_id`)

### `billing_payments`
id · invoice_id (fk) · amount (centimes) · method (enum: cash/transfer/
card/mobile_money...) · paid_at · reference, nullable · recorded_by ·
timestamps

## 6bis. Payroll (système de paie par répartition — décision du 2026-08-19)

Modèle : **pas de salaire fixe**. Une cagnotte (`pool_amount`) est
partagée entre les soignants d'un centre sur une **période à durée
libre** (le manager décide — 3 jours, semaine, mois...), au prorata de
la **présence** de chaque soignant sur la période et de son
**coefficient de grade**. Un système d'**avances sur salaire**
(déductibles du prochain versement) complète l'ensemble. Voir
`app/Domains/Billing/Services/PayPeriodCalculator.php` pour l'algorithme
détaillé et documenté.

### `practitioners_attendances` (domaine Practitioners, pas Billing)
Présence factuelle d'un soignant à son centre, jour par jour — source de
vérité pour le calcul de paie. Table dédiée plutôt que dérivée des
séances de traitement : la présence physique est un concept distinct de
"a-t-il traité un patient ce jour-là".

id · practitioner_id (fk) · center_id (fk) · date · present (bool,
default true — permet aussi d'enregistrer une absence explicite) ·
notes, nullable · recorded_by (fk `users`, nullable) · timestamps ·
unique(practitioner_id, date)

### `billing_pay_periods`
id · center_id (fk) · starts_at · ends_at (durée libre, décidée par le
manager à chaque période) · pool_amount (centimes) · currency · notes ·
created_by · timestamps
→ statut (draft/calculated/finalized/paid) via `spatie/laravel-model-status`

### `billing_pay_period_shares`
Part calculée d'un soignant pour une période donnée. `attendance_days`
et `grade_coefficient_snapshot` sont des **snapshots** au moment du
calcul — un changement de grade après coup ne doit jamais changer
rétroactivement une part déjà calculée/versée.

id · pay_period_id (fk) · practitioner_id (fk) · attendance_days (int,
snapshot) · grade_coefficient_snapshot (décimal, snapshot) ·
gross_amount (centimes, avant avances) · advances_deducted_amount
(centimes) · net_amount (centimes, = gross − avances, jamais négatif) ·
paid_at, nullable · timestamps · unique(pay_period_id, practitioner_id)
→ statut (pending/paid) via `spatie/laravel-model-status`

### `billing_salary_advances`
id · practitioner_id (fk) · amount (centimes) · currency · granted_at ·
reason, nullable · granted_by (fk `users`, nullable) ·
pay_period_share_id (fk `billing_pay_period_shares`, nullable — renseigné
une fois l'avance effectivement déduite d'un versement réel, `null` =
encore en attente) · timestamps
→ statut (pending/approved/deducted/cancelled) via `spatie/laravel-model-status`

### `billing_expenses`
id · center_id (fk) · expense_category_option_id (fk `enum_options`,
`enum_type = expense.category`) · amount (centimes) · currency ·
expense_date · description · attachment_media_id, nullable · recorded_by
· timestamps
→ statut (draft/approved) via `spatie/laravel-model-status`

## 6ter. Paie conventionnelle (fondations — décision du 2026-08-19)

Certains centres voudront un vrai système de paie (contrat, charges
patronales/salariales, cotisations versées à des organismes), pas le
modèle de cagnotte partagée. `centers.payroll_mode` (`PayrollMode` enum
PHP : `pool_sharing`/`conventional`) est le point de bascule — décidé
par centre, pas globalement.

**Volontairement schéma seulement à ce stade** — pas de moteur de calcul
de bulletin de paie ("on fera à la fin", une fois les gros modules
posés). S'inspire de la structure `Payroll` d'un projet de référence
(`Employment`, `Organism`, `Bonus` observés dans son
`ObserverServiceProvider`) sans copier son implémentation (non
disponible dans l'export fourni — dossiers vides).

### `billing_employments`
id · practitioner_id (fk) · center_id (fk) · contract_type, nullable
(volontairement libre, varie trop par pays pour être figé maintenant) ·
base_salary_amount, nullable (centimes) · currency, nullable ·
started_at · ended_at, nullable · notes · timestamps
→ statut (active/terminated) via `spatie/laravel-model-status`

### `billing_payroll_organisms`
Organisme collecteur (sécurité sociale, impôts, retraite...) — diffère
radicalement par pays, d'où `country_id` obligatoire plutôt qu'une liste
globale.

id · country_id (fk) · type_option_id (fk `enum_options`,
`enum_type = payroll_organism.type`) · name · active · timestamps

### `billing_payroll_charges`
Taux de cotisation/charge — définition seulement, pas encore appliquée
par un calculateur.

id · country_id (fk) · organism_id (fk `billing_payroll_organisms`) ·
label · rate_percent (décimal) · charge_type (`employer`/`employee`) ·
active · timestamps

### `billing_bonuses`
Prime ponctuelle, valable dans les deux modes de paie (`pay_period_id`
nullable — un centre en mode conventionnel peut ne jamais l'utiliser).

id · practitioner_id (fk) · pay_period_id (fk `billing_pay_periods`,
nullable) · amount (centimes) · currency · reason, nullable ·
granted_by (fk `users`, nullable) · granted_at · timestamps

⚠️ **Prochaine étape quand ce mode sera activé pour de vrai** : un
service `PayslipCalculator` (nom provisoire) qui applique
`billing_payroll_charges` sur `billing_employments.base_salary_amount`
pour produire un bulletin net/brut — pas encore écrit, volontairement.

---

## 7. Reporting (statistiques authentifiables)

### `reporting_report_snapshots`
id · type (enum: by_zone/by_country/by_center/by_category/by_disease/
success_rate) · scope_params (json — filtres appliqués) · generated_at ·
generated_by (fk `users`) · content_hash (sha256) · signature (base64) ·
verification_token (unique, pour l'URL `/verify/{token}`) ·
file_path (PDF stocké) · timestamps

---

## Notes transverses

- **Multi-devise** : `currency` en ISO 4217 sur toutes les tables
  monétaires — même si tout démarre probablement en une seule devise par
  pays, ça évite une migration douloureuse plus tard.
- **Montants toujours en centimes** (integer), jamais en float — décision
  déjà actée sur Geneva Bengal, reconduite ici.
- **`draft`/`confirmed`** présent sur `patients`, `treatments`,
  `scheduling_appointments`, `billing_expenses` — ce sont les entités
  saisies via wizard/formulaire long, donc concernées par la sauvegarde
  continue. **`treatment_sessions` n'a volontairement pas ce
  statut** (décision du 2026-08-20, révise l'intention initiale) — une
  séance est une saisie courte en une fois (ce qui s'est passé pendant
  un rendez-vous), pas un formulaire long autosauvegardé ; CRUD simple.
  Les entités de référence (`countries`, `centers`, `catalog_products`...)
  n'ont pas ce statut non plus, elles sont gérées en CRUD admin classique.
- **`practitioners.full_code`** recalculé automatiquement (observer) à la
  création/modification de `center_id`/`matricule` — jamais saisi à
  la main, pour garantir l'unicité et la cohérence pays+centre.
- **Tables du domaine Patients sans préfixe `patients_` depuis
  2026-08-20** — `diseases`, `disease_categories`, `disease_subcases`,
  `care_categories`, `care_items`, `treatments`, `treatment_diseases`,
  `treatment_sessions`, `treatment_session_disease_progress`,
  `treatment_session_care_items`, `external_medical_records` (celle-ci
  toujours pas construite). Retiré car le préfixe créait de la
  confusion sans bénéfice — contrairement aux autres domaines
  (`scheduling_*`, `catalog_*`...), Patients n'a pas de risque de
  collision de nom avec un autre domaine sur ces tables précises. Seule
  la table ancre `patients` restait déjà sans double-préfixe
  (`patients_patients` n'a jamais existé).
- **Auto-suggestion + édition libre, un pattern commun à trois champs
  (2026-08-20)** — `centers.code`, `practitioners.matricule` sont tous
  les deux auto-suggérés (prochain numéro libre dans le scope parent)
  mais restent éditables dans le formulaire ; `patients.patient_number`
  suit la même logique de génération mais n'est **jamais** éditable
  (l'utilisateur ne l'a pas demandé pour ce champ). Les trois services
  (`CenterCodeGenerator`, `PractitionerCodeGenerator::
  suggestNextMatricule()`, `PatientNumberGenerator`) partagent le même
  algorithme (`MAX(colonne) + 1` scopé au parent, zero-paddé), sans
  factorisation en un service commun — trois usages distincts sur des
  colonnes de tailles différentes (2/3/4 chiffres) et des modèles
  différents, pas encore assez de règles partagées pour justifier une
  abstraction (voir CLAUDE.md "Services — Action classes, pas de CRUD
  wrapper générique").

### `practitioner_time_offs` (2026-09-29)

Exception ponctuelle datée (congé, arrêt maladie, formation...) —
distincte du planning récurrent `practitioner_availabilities`.

| Colonne | Type | Notes |
|---|---|---|
| `id` | bigint | |
| `practitioner_id` | fk `practitioners` | cascade delete |
| `starts_on` | date | |
| `ends_on` | date | **inclusif** — congé d'un jour : `starts_on = ends_on` |
| `reason` | string(30), nullable | `vacation`/`sick_leave`/`training`/`other` (string, pas d'enum PHP) |
| `notes` | text, nullable | |
| `created_by` | fk `users` | |
| timestamps | | |

Index `(practitioner_id, starts_on, ends_on)`. Journées entières
uniquement (V1, pas de demi-journée). Pas d'`update` : modifier = supprimer
puis recréer.

**Sémantique bloquante** (à l'inverse des disponibilités hors horaires
centre, qui restent non bloquantes) : `AvailableSlotsResolver` ne renvoie
aucun créneau un jour couvert, et `NoTimeOffConflict` (sur `starts_at` de
`Store`/`UpdateAppointmentRequest`) refuse le RDV. Poser un congé
**n'annule jamais** les RDV déjà planifiés sur la période : le contrôleur
compte ceux non `cancelled`/`no_show`/`completed` et renvoie le nombre en
flash (`flash.time_off_affected_appointments`) pour avertir.

### `center_closures` (2026-09-29)

Fermeture exceptionnelle d'un centre entier (jour férié, travaux,
événement) — pendant centre de `practitioner_time_offs`.

| Colonne | Type | Notes |
|---|---|---|
| `id` | bigint | |
| `center_id` | fk `centers` | cascade delete |
| `starts_on` | date | |
| `ends_on` | date | **inclusif** |
| `label` | string | texte libre (motifs trop variés pour une liste fermée), affiché tel quel dans l'agenda |
| `notes` | text, nullable | |
| `created_by` | fk `users` | |
| timestamps | | |

Index `(center_id, starts_on, ends_on)`. Journées entières uniquement, pas
d'`update`. **Bloquant pour tous les praticiens du centre** :
`AvailableSlotsResolver` (centre résolu depuis le praticien) et
`NoCenterClosureConflict` (sur `starts_at`). N'annule jamais les RDV
existants : le décompte flashé (`flash.time_off_affected_appointments`,
même clé que les congés) porte sur **tous** les RDV actifs du centre dans
la période. Autorisations (`CenterClosurePolicy`) : super_admin/admin sur
tout centre, manager sur son centre actif — mêmes règles que les horaires
d'ouverture (`CenterPolicy::manageOperatingHours()`).

### Récapitulatif — quatre notions de disponibilité

| Notion | Table | Portée | Contrainte | Rôle |
|---|---|---|---|---|
| Horaires du centre | `center_operating_hours` | centre, récurrent hebdo | **non bloquante** | plage d'affichage de la grille agenda uniquement |
| Disponibilité praticien | `practitioner_availabilities` | praticien, récurrent hebdo | source des créneaux | seule source de ce qui est réservable ; peut dépasser les horaires du centre (visio tardive...) |
| Congé praticien | `practitioner_time_offs` | un praticien, plage de dates | **bloquante** | absent, aucun cas où le laisser réservable serait valide |
| Fermeture centre | `center_closures` | tout le centre, plage de dates | **bloquante** | centre fermé, donc aucun praticien réservable ce jour-là |

Les notions récurrentes décrivent un fonctionnement normal (on laisse les
exceptions passer) ; les notions datées décrivent une absence réelle (on
bloque). Aucune ne se déduit d'une autre. Aucune notion bloquante n'annule
un RDV déjà pris — elle avertit, un humain tranche.


## Modules, réglages par centre, facturation (2026-11-16)

### `centers` — colonnes ajoutées
- `currency` string(3), défaut `EUR` — devise des factures du centre.
- `timezone` string, défaut `UTC` — utilisé pour l'heure des rappels.
- `modules` json nullable — modules activés (`null` = tous). Voir
  `App\Domains\Core\Support\Modules`.
- `settings` json nullable — `session_price_in_person`,
  `session_price_remote`, `default_session_duration`, `default_modality`.

### `users.modules`
json nullable — restriction propre au compte (`null` = aucune). Les
modules effectifs sont l'intersection avec ceux du centre actif.

### `center_care_item_prices`
`center_id`, `care_item_id`, `price` decimal(12,2) ;
`unique(center_id, care_item_id)`. Une ligne absente = soin non facturé.

### `billing_invoices`
`center_id`, `patient_id`, `treatment_id` nullable, `number` (unique par
centre, `F-AAAA-00001`), `currency`, `issued_on`, `total`, `paid_total`
(cache recalculé par `Invoice::refreshTotals()`), `notes`,
`cancelled_at`, `created_by`. **Pas de colonne statut** : dérivé
(annulée / payée / partielle / non payée).

### `billing_invoice_lines`
`invoice_id`, `label`, `quantity`, `unit_price`, `total`,
`treatment_session_id` nullable (une séance est « facturée » dès qu'une
ligne d'une facture non annulée la référence), `care_item_id` nullable.
Depuis le 2026-12-10, **toutes** les lignes proposées pour une séance
portent `treatment_session_id` : la ligne « Séance du … » **et** chaque
produit donné pendant la séance. Une séance facturée par ses seuls
produits n'est donc plus reproposée. À la création, le serveur refuse
une séance d'un autre patient, ou déjà sur une facture non annulée.

### `billing_payments`
`invoice_id`, `amount`, `method` (`cash`, `card`, `mobile_money`,
`bank_transfer`, `cheque`, `other`), `paid_on`, `reference`, `notes`,
`received_by`. Un paiement ne peut pas dépasser le reste à payer.

### Champs traduisibles
Les règles `*.ar` (nullable) ont été ajoutées à côté de `*.fr`/`*.en` :
l'arabe est optionnel et retombe sur le français.


## Facturation — avoirs, dépenses, séquences, tarifs par catégorie (2026-11-17)

- `care_categories.pricing_mode` string(10), défaut `item` : `item` (prix par soin, `center_care_item_prices`), `category` (forfait par séance, `center_care_category_prices`), `none` (jamais facturé).
- `center_care_category_prices` : `center_id`, `care_category_id`, `price` ; unique(centre, catégorie).
- `billing_invoices.credited_total` : cache de la somme des avoirs. Dû = `total - credited_total - paid_total` (négatif = trop-perçu à rembourser).
- `billing_credit_notes` : `center_id`, `invoice_id`, `number` (`AV-AAAA-NNNNN`, unique par centre), `amount`, `issued_on`, `reason`, `created_by`.
- `billing_payments.amount` peut être **négatif** : c'est un remboursement.
- `billing_sequences` : `center_id`, `type` (`invoice`/`credit_note`), `year`, `last_number` ; unique(centre, type, année). Lu sous verrou.
- `billing_expenses` : `center_id`, `category_option_id` (→ `enum_options`, type `expense.category`), `label`, `supplier`, `amount`, `currency`, `spent_on`, `method`, `reference`, `notes`, `created_by` ; index(centre, date).
- `user_center_modules` : `user_id`, `center_id`, `modules` (JSON) ; unique(utilisateur, centre). Restriction posée par le manager du centre, sans effet sur les autres centres du compte. Pas de ligne = pas de restriction.
- `billing_invoice_lines` : + `description` (text, nullable), `care_category_id` (FK nullable, ligne forfait).
- `billing_invoices` : + `subtotal` (somme des lignes), `discount_amount`, `discount_percent` (nullable, si saisie en %), `discount_reason_option_id` (→ `enum_options`, type `invoice.discount_reason`), `discount_note`. `total` = net à payer = `subtotal − discount_amount`.
- `billing_invoice_installments` : `invoice_id`, `due_on`, `amount`, `position` ; index(facture, date). État de chaque échéance dérivé (payé imputé sur la plus ancienne).
- `patients` : + `discount_percent`, `discount_reason_option_id` (tarif solidaire, pré-appliqué aux nouvelles factures).
