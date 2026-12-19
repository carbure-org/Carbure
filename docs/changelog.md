---
title: "Changelog : les versions de Carbure"
description: "Toutes les versions de Carbure, de la 1.0.0 à aujourd'hui : nouveautés, corrections et ce qu'il faut faire en mettant à jour."
icon: material/history
---

# Changelog

Les versions de Carbure, de la plus récente à la plus ancienne. Le détail de chaque
version (toutes les pull requests) est dans ses
[notes de version sur GitHub](https://github.com/carbure-org/Carbure/releases).

Avec Docker, la mise à jour se fait par `docker compose pull && docker compose up -d` (voir
[Mettre à jour](installation.md#mettre-a-jour)) : les migrations de la base sont appliquées
au démarrage du conteneur, et le code fonctionne avant elles. Sur un serveur web existant,
appliquez-les depuis le bandeau du portail ou avec `php tools/migrate.php`. Sur YunoHost,
la mise à jour du paquet s'en charge (voir [YunoHost](yunohost.md#mettre-a-jour-carbure)).
Sauvegardez la base avant chaque mise à jour.

## 1.14.0 — à paraître

**Nouveautés**

- **Soldes des comptes** sur la page d'accueil : le solde donné par la banque à la dernière
  synchronisation de chaque compte synchronisé, avec sa date, et le total par devise.
- **Alertes de solde** : chacun reçoit une notification (push ou e-mail, désactivée par
  défaut) quand le solde d'un compte synchronisé passe sous ou au-dessus d'un montant, une
  fois par franchissement. Elles se règlent dans **Mon profil → Notifications**.
- **Règles avec conditions** : une règle de catégorisation combine plusieurs conditions
  (libellé, montant, sens), toutes ou au moins une ; les règles s'appliquent dans l'ordre
  choisi (la première qui correspond l'emporte), se désactivent sans être supprimées et
  affichent le nombre de transactions concernées avant l'enregistrement. Les règles
  existantes sont reprises telles quelles.
- **Rôle lecture seule** : un membre du foyer peut tout consulter sans rien modifier ;
  le portail lui masque les actions d'écriture et l'API les refuse.
- **Se déconnecter partout** depuis le profil, et pour un utilisateur depuis l'onglet
  Utilisateurs ; changer de mot de passe déconnecte les autres appareils.
- **Chiffrement des identifiants bancaires** gardés par woob, avec une clé donnée en
  dehors du dossier de données (voir *À la mise à jour*), et **modification des
  identifiants** d'une banque connectée, sans perdre ses comptes ni ses transactions.
- **Administration → Appareils** : tous les appareils de l'instance, et leur suppression.
- La case **Transaction vérifiée** est en haut de la fenêtre d'une transaction, à côté du montant.
- Le bandeau d'une nouvelle version se remarque mieux et se ferme d'un clic.
- **Administration → Labo** : des options expérimentales, désactivées par défaut. La
  première signale les transactions dont le libellé figure dans
  [ScamPrint](https://github.com/carbure-org/Carbure-ScamPrint), un référentiel ouvert de libellés
  bancaires signalés comme frauduleux : un badge **Signalé** dans la liste, des conseils et
  où signaler la fraude dans le détail, et une notification au foyer ; l'onglet en montre
  un aperçu sur une transaction fictive. C'est un signal, pas un verdict ; rien sur
  l'instance n'est envoyé.
- Une nouvelle sous-catégorie prend la couleur de sa catégorie parente.
- **Règles par catégorie** : l'onglet Règles range les règles par catégorie, comme l'onglet
  Catégories ; la vue **Par priorité** garde l'ordre d'application et le change.
- **Recherche par montant** : un montant tapé dans la recherche (`42,50`, `-42.5`) trouve
  les transactions de ce montant ; un montant entier (`42`) celles de 42,00 à 42,99.
- Le menu **Administration** n'a plus d'onglet **API** : la documentation de l'API
  (Swagger UI) reste à l'adresse `/swagger/` du serveur.
- **Administration → Logs** : le message de chaque entrée est replié jusqu'au clic sur sa
  ligne.
- **ScamPrint** : le référentiel est vérifié une fois par semaine et téléchargé seulement
  s'il a changé.
- Sous une synchronisation en échec, le bouton de mise à jour des modules bancaires
  disparaît : il reste dans l'en-tête de l'onglet Comptes.

**Corrections**

- **Synchronisation** : une même transaction sur deux comptes suivis du foyer n'est plus
  écartée comme doublon ; changer le numéro d'un compte déplace ses transactions ; une
  banque dont les identifiants ne se déchiffrent pas n'empêche plus les autres de se
  synchroniser ; le fichier des banques de woob est remplacé d'un coup, sans risque de le
  perdre sur une écriture interrompue.
- **Import d'un relevé** : l'aperçu tient compte du compte choisi.
- **Validation dans l'application de la banque** (Crédit Mutuel notamment) : une validation
  attendue en vain est traitée comme une authentification forte. Le foyer est prévenu qu'elle
  est nécessaire, le portail propose de l'approuver, et la synchronisation ne relance pas
  une nouvelle attente de 10 minutes.
- **Catégories** : une catégorie qui a des sous-catégories n'est plus proposée pour classer
  une transaction à la main ; à l'ajout d'une sous-catégorie, le portail signale les règles
  qui visent encore la catégorie parente.
- **Budget** : une catégorie de dépense plus remboursée que dépensée dans le mois affiche
  le montant reçu, en vert, au lieu de 0.
- **Réseau local en HTTP** : la connexion ne boucle plus quand `public_url` est en HTTPS.
- **Agent IA (MCP)** : le refus du jeton dans l'URL renvoie vers OAuth.

**Sécurité**

- La session du portail est gardée dans un cookie `HttpOnly`, et non plus dans le
  navigateur ; les lectures avec ce cookie depuis un autre site sont refusées.
- Les sessions sont révoquées au changement de mot de passe, à la suppression d'un
  utilisateur et par *Se déconnecter partout*.
- **Agent IA (MCP)** : le jeton dans l'URL (`?token=`) est refusé par défaut, et une
  session du portail n'y est jamais acceptée.
- Le dernier administrateur ne peut plus être supprimé ni rétrogradé.
- Changer son mot de passe ou son e-mail demande le **mot de passe actuel**, et un mot de
  passe a 8 caractères au minimum.
- Les erreurs internes (base de données, erreur de PHP) répondent `500 Internal server
  error` avec leur `uid` : le détail reste dans les journaux.
- L'image Docker embarque les correctifs Alpine publiés depuis la 1.13.0
  (OpenSSL, BusyBox, libxml2, Expat, nginx).

**À la mise à jour**

- **Chiffrer les identifiants bancaires (recommandé)**. Sans rien faire, tout fonctionne
  comme avant : les identifiants restent en clair dans `data/woob` et la page **Comptes**
  le signale aux administrateurs. Pour les chiffrer :
    1. générez une clé : `openssl rand -base64 32` ;
    2. **gardez-en une copie hors du serveur et de ses sauvegardes** (gestionnaire de mots
       de passe) : sans elle, il faudra ressaisir les identifiants de chaque banque ;
    3. donnez-la au conteneur, **jamais dans `data/`** :
        - Docker Compose : ajoutez `CARBURE_SECRET_KEY=<clé>` dans `docker/.env` et
          décommentez la ligne `CARBURE_SECRET_KEY` de `docker/docker-compose.yml` ;
        - Synology : conteneur arrêté → **Modifier** → **Environnement** → variable
          `CARBURE_SECRET_KEY` (voir [Sécuriser l'installation](synology.md#securiser-linstallation)) ;
        - ou un secret Docker nommé `carbure_secret_key` ;
    4. redémarrez Carbure : les identifiants déjà enregistrés sont chiffrés au prochain
       appel à woob.

    Détails, remplacement de la clé et cas d'erreur :
    [Chiffrement des identifiants bancaires](securite.md#chiffrement-des-identifiants-bancaires).
- **Agent IA configuré avec `?token=` dans l'URL** (ChatGPT notamment) : il ne se
  connecte plus. Passez-le à OAuth ou à l'en-tête `Authorization`, ou réactivez **Autoriser
  le jeton dans l'URL** dans l'onglet **Agent IA** ; révoquez et recréez les jetons déjà collés
  dans une URL (voir [Jeton dans l'URL](mcp.md#jeton-dans-lurl)).
- **Reconnexion** : chacun se reconnecte une fois dans le portail (la session passe dans
  un cookie). Après un changement de mot de passe depuis l'application mobile, celle-ci
  revient à son écran de connexion.
- **Scripts et clients de l'API** : le champ `is_admin` des utilisateurs est obsolète, `role`
  fait foi. `is_admin` est encore renvoyé (déduit du rôle) et accepté par `POST|PUT /user`.
- Sept migrations : `2026-11-25_transaction_account`, `2026-11-27_user_tokens_valid_after`,
  `2026-11-28_user_role`, `2026-11-29_category_rule`, `2026-12-18_user_drop_is_admin`,
  `2026-12-18_bank_account_balance` et `2026-12-18_balance_alert`.

## 1.13.0 — 23 novembre 2026

**Nouveautés**

- **Commentaire** libre sur une transaction et **note** sur un budget.
- **Insights** : les cartes se réordonnent par glisser-déposer ; un insight négatif
  affiche son signe moins.
- **Tendances** : graphiques personnalisés et comparaison de catégories.
- **Catégories** : une catégorie peut être marquée **sans budget** (elle passe dans la
  section *Non budgétées et hors budget*, sans dépassement) ; une sous-catégorie s'ajoute
  depuis la ligne de sa catégorie parente ; le choix d'une catégorie propose d'abord celles
  du sens de la transaction (dépense ou revenu).
- **Changer la catégorie** des transactions sélectionnées, ou d'une transaction depuis
  l'onglet Budget, qui liste aussi les transactions non catégorisées.
- **Import d'un relevé** : le compte des transactions importées se choisit dans l'aperçu.
- La barre des transactions récurrentes se replie, comme la barre de sélection.
- **Purge** des données du foyer depuis **Administration → Purge**, depuis le réseau local
  uniquement (voir [Purge](portail.md#purge-menu-administration)).
- **Agent IA (MCP)** : outils d'analyse par mois, séries récurrentes, doublons et
  transactions ponctuelles.
- **Docker** : au premier démarrage, le trousseau officiel du dépôt woob est approuvé
  automatiquement s'il correspond à l'empreinte connue de Carbure ; un autre trousseau
  reste à approuver à la main dans l'onglet Comptes.

**Corrections**

- Un remboursement plus grand que la dépense n'est plus compté comme un dépassement.
- Le budget d'une catégorie parente montre les transactions posées directement sur elle.
- **Synchronisation** : le réglage `woob_relabel` (désactivé par défaut, voir
  [`[woob]`](configuration.md#woob)) remplace une transaction dont le module woob a corrigé
  le libellé, au lieu de l'enregistrer une seconde fois.
- Les données de démonstration se rechargent chaque jour et finissent au mois en cours.
- **Accessibilité** : le nom accessible des contrôles reprend leur texte visible.

**Sécurité** : l'image Docker est reconstruite sur PHP 8.5.13 pour les correctifs Alpine.

**À la mise à jour**

- Trois migrations : `2026-11-06_budget_note`, `2026-11-07_insight_position` et
  `2026-11-19_transaction_comment`.

## 1.12.0 — 1er novembre 2026

**Nouveautés**

- **Ventilation** d'une transaction sur plusieurs catégories.
- **Comptes manuels** et **transactions saisies à la main**, sur un compte manuel ou
  synchronisé ; les comptes synchronisés et manuels ont chacun leur bloc, et le **+** des
  comptes synchronisés remplace *Connecter une banque*.
- **Tags** pour suivre le coût d'un projet : liste et synthèse d'un tag, choix d'un tag
  au clavier avec autocomplétion (voir [Tags](portail.md#tags)).
- **Recherche avancée** des transactions par montant, type, catégories, comptes et
  période ; les filtres actifs s'affichent sous la barre de recherche.
- **Transactions** : vue allégée avec une barre de recherche et un bandeau des récurrentes ;
  suppression et sélection de toutes les transactions affichées ; la **date comptée**
  d'une transaction se change pour la faire compter dans le mois précédent ou suivant.
- **Insights** : les principaux sont activés par défaut, les autres s'ajoutent avec le
  bouton **+** ; une **alerte** prévient quand un insight franchit un seuil (alertes
  incluses dans les sauvegardes).
- **Règles** : une catégorie choisie à la main n'est jamais écrasée ; montant facultatif
  sur une règle.
- **Budget** : la copie du budget précédent n'est proposée que si le mois n'en a pas.
- **Agent IA (MCP)** : proposer un insight à partir d'un besoin exprimé en langage naturel.
- **Docker** : `SYNC_INTERVAL` est déclaré dans l'image.

**Corrections**

- Onglet Transactions adapté au téléphone : chiffres compacts et un seul défilement.
- Les paiements de la banque restent comptés dans les insights une fois une transaction
  ventilée ; une ventilation répartit tout le montant de la transaction.
- Les sous-budgets sont rechargés à chaque chargement des budgets.
- Les vérifications de santé de l'API sont journalisées au niveau debug.

**À la mise à jour**

- Sept migrations : `2026-10-30_transaction_split`, `2026-10-31_tags`,
  `2026-11-01_insight_enabled`, `2026-11-02_category_source`, `2026-11-03_insight_alert`,
  `2026-11-04_insight_largest_expense` et `2026-11-05_rule_amount`.

## 1.11.0 — 27 octobre 2026

**Nouveautés**

- **Portail sur téléphone** : les onglets du quotidien passent dans une barre en bas de
  l'écran, les autres, le profil, le thème et la déconnexion dans son menu **Plus** ;
  l'en-tête tient sur une ligne.
- **Calendrier** des transactions récurrentes du mois dans l'onglet Transactions.
- **Règles** : le réglage **Conserver les catégories existantes** (désactivé par défaut)
  limite les règles aux transactions non catégorisées.
- **Données à jour sans recharger** : chaque réponse de l'API porte les versions des
  données (en-tête `X-Carbure-Changes`) ; le portail recharge l'onglet ouvert quand un
  autre membre du foyer ou une synchronisation a changé ce qu'il affiche.
- **Messages d'erreur traduits** : le portail affiche les erreurs de l'API dans la langue
  de l'utilisateur. L'API ajoute un code stable (`error_code`, `params`) à ses erreurs,
  sans changer les champs existants (voir [API](api.md#code-stable-dune-erreur)).
- **Appareils** : une application mobile connectée sans jeton de notification apparaît
  dans **Mon profil → Mes appareils** ; son jeton s'enregistre dès qu'elle en reçoit un.
- **Port publié** : `CARBURE_PORT` (dans `docker/.env`) choisit le port de
  `docker/docker-compose.yml`, `8080` par défaut.
- Le [paquet YunoHost](yunohost.md) est disponible.

**Corrections**

- **Banques** : les banques qui demandent une validation dès la première connexion
  (Crédit Mutuel…) se connectent depuis le portail ; les modules qui demandaient des
  paquets Python absents (Banque Populaire, Caisse d'Épargne, Société Générale…) se
  chargent ; le choix de la région de Banque Populaire est accepté. À la première banque,
  un avertissement rappelle que la synchronisation dépend des connecteurs de woob.
- Les messages s'affichent au-dessus des fenêtres ; un interrupteur refusé par l'API
  revient à sa position.

**Sécurité** : nginx accepte 30 tentatives de connexion par minute et par client
(`/api/user/login`, `/api/user/login/mfa`, `/api/oauth/token`), au-delà il répond `429`.

**À la mise à jour**

- Deux migrations : `2026-10-28_device_without_token` et `2026-10-29_data_change`.
- **Derrière un proxy inverse**, l'adresse du client est lue dans `X-Forwarded-For` quand
  le proxy a une adresse privée (par défaut) : si votre proxy a une autre adresse,
  renseignez `TRUSTED_PROXIES`, sinon tout le foyer partage la même limite de connexions.
  Après la mise à jour, vérifiez que les logs montrent bien les adresses des clients. Voir
  [Limitation des connexions](securite.md#limitation-des-connexions).

## 1.10.0 — 23 octobre 2026

**Nouveautés**

- **Alertes de budget** avec un **seuil global** (tous les budgets), désactivable, et des
  **seuils par catégorie** (**Mon profil → Notifications**).
- **Salaire de fin de mois** : un virement reçu daté **du 25 ou après** est rattaché au
  mois suivant (auparavant à partir du 26). Le jour se règle avec `next_month_day`
  (**Administration → Paramètres**, `0` pour ne jamais déplacer un virement).
- **Nouvelle version** : un bandeau prévient les administrateurs quand une version de
  Carbure est publiée. Le serveur demande la dernière version à l'API publique de GitHub
  une fois par jour, sans rien envoyer sur l'instance ; `update_check=false` le désactive.
- **Installation scriptée** : `tools/install.php` installe Carbure sans l'assistant web
  (voir [Lancer l'assistant](installation.md#3-lancer-lassistant)) ; il sert au
  [paquet YunoHost](yunohost.md).
- Les applications mobiles sont publiées : liens App Store et Google Play dans **Mon
  profil → Mes appareils**.

**À la mise à jour**

- Migration `2026-10-27_budget_alert_threshold` : les réglages des alertes sont repris ;
  un utilisateur qui surveillait un seul budget garde ce budget, à son seuil, sans seuil
  global.
- Le nouveau jour du salaire ne concerne que les transactions importées ou synchronisées
  après la mise à jour.
- **Première installation avec Docker Compose** : `docker compose pull && docker compose up -d`
  utilise l'image publiée (sans `pull`, Compose construisait l'image depuis le clone).

## 1.9.1 — 21 octobre 2026

**Sécurité** : l'image exige PHP 8.5.12, qui corrige la faille PHP2Shell. Mettez à jour
sans attendre ; aucune migration.

## 1.9.0 — 20 octobre 2026

**Nouveautés**

- **Devise** : nouveau réglage facultatif `currency` (code ISO 4217, `EUR` par défaut)
  dans **Administration → Paramètres**, pour afficher les montants dans une autre devise
  (aucune conversion).

**Corrections**

- **Synchronisation** : chaque compte commence par la liste des comptes de sa banque
  (`woob bank list`) avant ses opérations ; certains modules (Crédit Mutuel) ne trouvaient
  pas le compte sans elle. Un compte que la banque ne liste plus finit en erreur, avec un
  message explicite, au lieu de « Account not found ».

**À la mise à jour** : aucune migration.

## 1.8.0 — 18 octobre 2026

**Nouveautés**

- **Administration → Push mobile** : l'inscription de l'instance à Carbure Push, sa clé et
  l'état du service.
- **Mes appareils** liste aussi les navigateurs web connectés au portail.
- Un **QR code** dans **Mes appareils** ouvre les applications mobiles sur ce serveur.

**Corrections** : un réglage facultatif de woob laissé vide n'est plus écrit.

**À la mise à jour**

- Migration `2026-10-26_user_browser` (sans elle, aucun navigateur n'est listé).
- Le réglage `push_url` disparaît : le service de notifications est toujours Carbure Push
  (`https://api.carbure.org`), une valeur restée dans `/data/conf/prod.ini` est ignorée.
- Le QR code donne aux applications mobiles l'adresse de l'API : renseignez `public_url`
  (**Administration → Paramètres**) si le portail est aussi ouvert par une adresse locale.

## 1.7.0 — 18 octobre 2026

**Nouveautés** : l'[image de démonstration](installation.md#essayer-carbure-demo) crée un
compte `demo` / `carbure` et un mot de passe administrateur aléatoire, et tourne en lecture
seule, sans privilèges (`docker/demo`).

**Sécurité**

- Les requêtes des insights ne lisent que les tables du budget, avec une durée limitée.
- Les identifiants bancaires ne passent plus sur la ligne de commande de woob.

**À la mise à jour** : aucune migration.

## 1.6.0 — 17 octobre 2026

**Nouveautés**

- **Image de démonstration** avec MariaDB et des données d'exemple.
- **Double authentification** dans son propre onglet du profil, avec la liste des
  navigateurs de confiance.
- **Carbure Push** : `https://api.carbure.org` par défaut, et un consentement demandé
  avant l'inscription.
- Les catégories passent dans **Administration**.
- L'onglet **API** signale quand un proxy inverse bloque Swagger UI.

**Sécurité** : les données personnelles ne sont plus écrites dans les logs du serveur.

**À la mise à jour** : migration `2026-10-25_device_model` (modèle, système et version de
l'application de chaque appareil mobile, inconnus jusqu'à sa prochaine connexion). Elle
corrige aussi la plateforme des appareils Android déjà enregistrés, notés iOS jusque-là :
leurs notifications push repartent.

## 1.5.0 — 17 octobre 2026

**Nouveautés**

- **Authentification à deux facteurs** (TOTP), qu'un administrateur peut imposer.
- **Sauvegarde et restauration** des données du foyer dans **Administration →
  Sauvegarde** (un ZIP ; l'import **remplace** les données de chaque type importé).
- **Langues** : espagnol, italien, allemand et portugais.
- **Notifications push** par le service Carbure Push, pour iOS et Android.
- Profil en onglets, avec le choix du budget surveillé par les alertes.
- Documentation de l'API (Swagger UI) dans **Administration → API**.
- Un insight de départ « matelas de sécurité » et le [recueil de recettes
  d'insights](insights.md).

**À la mise à jour**, **dans cet ordre** :

1. **Sauvegardez la base**.
2. **Notifications push** : la 1.5.0 n'envoie plus elle-même les notifications à Apple
   (APNs) mais passe par Carbure Push. Tant que l'instance n'y est pas inscrite,
   **aucune notification push n'est envoyée** (le reste fonctionne normalement). En 1.5.0,
   l'adresse par défaut du service (`https://push.carbure.org`) n'est pas la bonne :
   renseignez `push_url` = `https://api.carbure.org` (adresse par défaut à partir de la
   1.6.0, réglage supprimé en 1.8.0). Inscrivez l'instance juste après la mise à jour
   (voir [Notifications push](installation.md#notifications-push-carbure-push)), puis
   retirez la section `[apns]` et la clé `.p8` de `/data/conf`.
3. **Mettez à jour** l'image. Trois migrations : `2026-10-23_device_platform` (`ios` pour
   les appareils existants), `2026-10-23_user_budget_alert_category` (tous les budgets
   surveillés pour les utilisateurs existants) et `2026-10-24_user_mfa` (tables vides).
4. **Vérifiez** que **Administration → API** affiche Swagger UI (sinon, le proxy inverse
   ajoute un en-tête `X-Frame-Options: DENY` à retirer pour `/swagger/`), et que le seuil
   des dépenses importantes est dans **Mon profil → Notifications**.

Avant d'imposer la double authentification (`mfa_required`), configurez-la sur votre
propre compte et gardez vos codes de récupération ; en cas de perte :
`mfa_required=false` dans `/data/conf/prod.ini`. Sur une instance qui n'est pas en
français, renseignez la catégorie d'épargne des **Tendances** (`savings_category`).
L'exemple de configuration ne contient plus la règle de nettoyage
`regex_label["/\s(CARTE.*|CARTE|CART|CAR|CA|C)$/"]=""` : gardez-la dans votre `prod.ini`
si elle y est (la retirer créerait des doublons de transactions par carte).

## 1.4.0 — 16 octobre 2026

**Nouveautés**

- **Import des relevés** des principales banques françaises et néobanques, un profil CSV
  par banque.
- **Notifications par email**, le canal choisi par chaque utilisateur, et **alertes de
  budget** quand les dépenses atteignent un seuil.
- **Thème** clair ou sombre, préférences d'affichage du système (contraste élevé, couleurs
  forcées) ; le portail s'installe comme une application.
- **Modules bancaires** mis à jour depuis la page **Comptes**, le dépôt de woob approuvé par
  un administrateur.
- Recherche des transactions au libellé proche, suppression d'une transaction, comptes
  suivis affichés sous leur banque.

**Sécurité** : aucune ressource externe (CDN) dans le portail ; le jeton de
synchronisation dans l'URL devient obsolète (en-tête `X-Sync-Token`).

**À la mise à jour** : cinq migrations (`2026-10-18_transaction_deleted`,
`2026-10-19_user_theme`, `2026-10-20_user_notification`,
`2026-10-21_user_budget_threshold`, `2026-10-22_budget_alert`). Une tâche planifiée qui
passe le jeton dans l'URL (`?token=…`) fonctionne encore : passez-le dans l'en-tête
`X-Sync-Token`.

## 1.3.0 — 13 octobre 2026

**Nouveautés** : `woob config update` à chaque démarrage du conteneur ; un nom lisible pour
chaque banque connectée ; suppression d'une banque depuis la page **Comptes** ; l'historique
gardé quand une synchronisation échoue, et une synchronisation planifiée relancée après une
validation sur le téléphone.

**À la mise à jour** : migration `2026-10-17_bank_backend_label`.

## 1.2.0 — 13 octobre 2026

**Nouveautés** : plusieurs identifiants d'une même banque ; des noms pour les comptes
suivis ; ajout des comptes en deux étapes, depuis ceux que woob liste ; synchronisation de
tous les comptes ; copie des budgets du mois précédent ; logs de débogage de woob dans le
journal de synchronisation.

**Sécurité** : la signature des modules woob est vérifiée (`gpgv`).

**À la mise à jour** : migration `2026-10-16_bank_account_label`.

## 1.1.0 — 11 octobre 2026

**Nouveautés** : validation de l'authentification forte d'une banque depuis le portail ;
import de relevé proposé sur un mois vide ; politique de sécurité.

**À la mise à jour** : `docker-compose.yml` peut passer MariaDB à une nouvelle version
majeure (voir [Mettre à jour](installation.md#mettre-a-jour)).

## 1.0.5 — 9 octobre 2026

**Nouveautés**

- **Transactions récurrentes** : un badge « Mensuelle » sur les transactions de chaque
  mois (salaire, loyer, abonnements, factures), et la liste de celles qui ne sont pas
  encore arrivées ce mois-ci.
- **Transactions identiques conservées** : deux vraies transactions identiques le même
  jour ne sont plus fusionnées.
- **Connexion simplifiée** : le portail trouve l'API tout seul.

**À la mise à jour** : `docker-compose.yml` passe à **MariaDB 13** (au lieu de 11).
Sauvegardez la base avant ; pour rester en MariaDB 11, gardez `image: mariadb:11`.

## 1.0.4 — 6 octobre 2026

**Nouveautés**

- **Démarrage rapide** : l'assistant d'installation propose environ 30 catégories,
  100 règles et 13 insights de départ.
- La **banque d'origine** dans le détail d'une transaction.
- Le mois et l'année dans l'en-tête, limités aux mois qui ont des transactions.
- **Logs** au format JSON Lines, avec l'adresse IP du client, et leur durée de
  conservation (`log_retention_days`).

**À la mise à jour** : migration `2026-10-15_transaction_bank`. Les logs existants sont
gardés indéfiniment tant que `log_retention_days` n'est pas renseigné ; un outil qui lit
`data/logs/carbure_*.log` doit lire le nouveau format.

## 1.0.3 — 5 octobre 2026

**Nouveautés** : **import de relevés** OFX/QFX, QIF, CSV et CAMT.053 avec aperçu des
doublons ; un flux du budget plus riche ; onglets **Paramètres** et **Synchronisation**
dans l'administration ; recherche dans le choix de la catégorie.

**À la mise à jour** : aucune migration. Hors Docker, autorisez des requêtes de 2 Mo
(`client_max_body_size 2m;`) pour l'import.

## 1.0.2 — 4 octobre 2026

**Nouveautés** : connexion de Claude au serveur MCP par OAuth 2.1, sans jeton ; budgets
par sous-catégorie ; menu **Administration** ; environnement de développement `./start.sh`.

**À la mise à jour** : migration `2026-10-14_oauth`. Derrière votre propre nginx, routez
`/.well-known/oauth-*` vers `src/api.php` comme `docker/nginx.conf`.

## 1.0.1 — 3 octobre 2026

Image Docker sur Alpine, beaucoup plus légère ; icônes des transactions aux couleurs de
leur catégorie ; correction de woob sur NAS (« config file … is readable by group or other
users »).

## 1.0.0 — 3 octobre 2026

Première version publique : transactions, budget et flux du mois, insights et tendances,
règles de catégorisation, synchronisation bancaire par woob depuis le portail, serveur MCP
pour les agents IA, profils administrateur et utilisateur, image Docker `amd64`/`arm64`
avec migrations automatiques.
