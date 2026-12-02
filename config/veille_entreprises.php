<?php

/*
| Agent Veille Rachat d'entreprise (docs/briefs/brief-agent-veille-rachat-entreprise.md).
| Tous les critères sont ici : les modifier ne demande aucun changement de code.
| Montants en euros, taux en pourcentage.
*/

return [

    /* ---------- Rentabilité et financement (étapes 1 et 4 bis) ---------- */

    // Éliminatoire quand l'EBE est connu. Inconnu : fouille si l'entreprise est assez grosse (voir « fouille »).
    'ebe_min' => 200_000,
    // Secteur « autre » seulement : dernier EBE connu, même ancien, sous ce seuil → écartée au filtre.
    'ebe_min_autre' => 100_000,
    // Annonce de cession sans EBE : écartée au filtre si son CA connu est sous ce montant.
    'annonce_ca_min' => 1_000_000,

    'apport' => ['min' => 800_000, 'max' => 1_100_000],

    // Calcul indicatif, à valider avec le banquier et l'expert-comptable.
    'financement' => [
        'duree_annees' => 7,
        'taux' => 4.5,
        'taux_is' => 25,
        // Part de l'EBE après IS consacrée à l'annuité ; le reste paie le dirigeant, les investissements et les imprévus.
        'part_annuite' => 60,
        'multiple_ebe_max' => 3.5,
        // « limite » jusqu'à apport max + 15 %, « non » au-delà.
        'marge_limite' => 15,
        // Mention « surendettée » affichée seulement au-delà de cette part d'apport pour réduire la dette existante.
        'surendettement_mention_min' => 50_000,
    ],

    /* ---------- Zone ---------- */

    'zones' => [
        'prioritaires' => ['84', '13', '30'],
        'secondaires' => ['04', '26', '34'],
    ],

    // Secteurs dont une cible hors zone est gardée (note réduite) : une marque se reprend de loin.
    'secteurs_hors_zone' => ['agroalimentaire', 'loisirs'],

    /* ---------- Secteurs (codes NAF) ---------- */

    'secteurs' => [
        'agroalimentaire' => [
            'libelle' => 'Agroalimentaire',
            'detail' => 'produits provençaux et méditerranéens (tapenades, olives, huiles, tartinables, apéritif), pâtes alimentaires, épicerie fine, bio, conserverie, biscuiterie, boissons ; marques vendues en GMS et épiceries fines',
            'naf' => [
                '10.39A', '10.39B', '10.41A', '10.41B', '10.71C', '10.71D', '10.72Z', '10.73Z',
                '10.82Z', '10.84Z', '10.85Z', '10.86Z', '10.89Z', '11.07A', '11.07B',
                '46.33Z', '46.37Z', '46.38B',
            ],
        ],
        'loisirs' => [
            'libelle' => 'Marques de loisirs',
            'detail' => 'marques de produits de loisirs (jeux, plein air, sport, hobby…), intérêt éventuel',
            // Proposition à valider : sport, jeux et jouets, cycles, bateaux de plaisance, gros de biens domestiques.
            'naf' => ['32.30Z', '32.40Z', '30.92Z', '30.12Z', '46.49Z'],
        ],
        // Tout autre code NAF non exclu : 3D, vérifications réglementaires, B2B à contrats récurrents…
        'autre' => [
            'libelle' => 'Autres secteurs',
            'detail' => 'tout autre secteur rentable et améliorable par l\'IA (ex. 3D, vérifications réglementaires, activités B2B à contrats récurrents)',
            'naf' => [],
        ],
    ],

    // Jamais retenus (écartés sans IA, gardés en base) : restauration.
    'naf_exclus' => ['56.10A', '56.10B', '56.10C', '56.21Z', '56.29A', '56.29B', '56.30Z'],

    /* ---------- Sources (étape 2) ---------- */

    'sources' => [
        'bodacc' => [
            'url' => 'https://bodacc-datadila.opendatasoft.com/api/explore/v2.1/catalog/datasets/annonces-commerciales',
            // Jugements retenus parmi les procédures collectives : ouverture, conversion, résolution du plan,
            // plan de cession. Les clôtures, dépôts de créances, interdictions de gérer… sont ignorés.
            'natures' => '/ouverture|conversion|r[ée]solution du plan|plan de cession/iu',
            // Avis qui citent seulement un jugement passé : jamais retenus (« Liste des créances nées après le jugement d'ouverture… »).
            'natures_exclues' => '/liste des cr[ée]ances|[ée]tat des cr[ée]ances/iu',
            // Procédures de conciliation : seule l'homologation de l'accord est publiée et retenue.
            'natures_conciliation' => '/homologation/iu',
            // Premier passage : nombre de jours relus.
            'premier_passage_jours' => 1,
        ],
        'recherche_entreprises' => [
            'url' => 'https://recherche-entreprises.api.gouv.fr',
            // 7 requêtes par seconde au plus : pause entre deux appels (millisecondes).
            'pause_ms' => 160,
            'cache_jours' => 7,
        ],
        'aspaj' => [
            'flux' => 'https://www.aspaj.fr/annonce/feed/',
        ],
        // Alertes des sites de cession, classées par l'agent mails du Mac (lucan-agent-mails).
        'mails' => [
            'libelle' => 'Agent/Veille cessions',
            'premier_passage_jours' => 30,
            'max_caracteres' => 15000,
            // Jamais lus (02/12/2026) : Flippa, micro-entreprises en ligne à l'étranger.
            'expediteurs_exclus' => ['flippa.com'],
        ],
    ],

    // Procédure collective sans annonce : écartée si l'entreprise est trop petite pour un EBE de 200 k€.
    // Gardée si l'effectif atteint la tranche (03 = 6 à 9 salariés) ou si le dernier CA publié atteint le seuil.
    // Effectif et CA tous deux inconnus : gardée dans ces secteurs (on n'écarte que si on sait qu'elle est trop petite).
    'taille_min' => [
        'tranche_effectif' => '03',
        'ca' => 1_000_000,
        'inconnue_gardee' => ['agroalimentaire', 'loisirs'],
    ],

    /* ---------- Murs ---------- */

    // Non requis : seulement un bonus si la société possède ou peut vendre ses murs.
    'murs_requis' => false,

    /* ---------- Fouille approfondie (étape 3 bis) ---------- */

    'fouille' => [
        'ca_min' => 2_000_000,
        // Si le CA est inconnu : tranche d'effectif INSEE (11 = 10 à 19 salariés).
        'tranche_effectif_min' => '11',
        'max_usd' => 0.50,
        // Une fouille plus chère est signalée (journal, puis Telegram à l'étape 6).
        'alerte_cout_usd' => 1.00,
        'max_par_mois' => 30,
        // Recherche web par le grand modèle : nombre de recherches au plus par fouille.
        'recherches_web_max' => 4,
        'exercices' => 10,
        'societes_liees_max' => 5,
        // Marge d'EBE habituelle du secteur (EBE / CA, quartiles 25 % et 75 %), par code NAF et tranche de CA.
        'ratios_secteurs_url' => 'https://data.economie.gouv.fr/api/explore/v2.1/catalog/datasets/ratios_inpi_bce_sectors/records',
    ],

    // Registre national des entreprises (INPI), compte gratuit sur data.inpi.fr : liste des comptes déposés.
    // Sans identifiant, la fouille s'en passe.
    'inpi' => [
        'url' => 'https://registre-national-entreprises.inpi.fr/api',
        'username' => env('INPI_USERNAME'),
        'password' => env('INPI_PASSWORD'),
    ],

    /* ---------- Potentiel de modernisation par l'IA (score 0 à 10) ---------- */

    'potentiel_ia' => [
        'indices' => [
            'site internet absent, ancien ou sans vente en ligne ; pas de présence sur les marketplaces',
            'réseaux sociaux absents ou abandonnés',
            'dirigeant âgé, entreprise ancienne, peu de recrutements sur des postes numériques ou marketing',
            'processus visiblement manuels (commandes par téléphone ou fax, catalogue PDF, pas d\'espace pro)',
            'marque connue localement mais peu diffusée au-delà',
        ],
        'pistes' => ['e-commerce', 'marketplaces', 'prospection GMS automatisée', 'prévision des ventes', 'service client', 'marketing'],
        'nombre_pistes' => 3,
    ],

    /* ---------- Notation sur 100 (étape 4) ---------- */

    // Poids en points, total 100.
    'poids' => [
        'rentabilite_financement' => 35,
        'secteur' => 20,
        'potentiel_ia' => 20,
        'qualite' => 15,
        'zone' => 5,
        'murs_synergies' => 5,
    ],

    // Rentabilité et finançabilité : moyenne des deux parts.
    'notation' => [
        // EBE (ou fourchette basse d'une fouille) qui donne toute la part de rentabilité, avant coefficient de source.
        'ebe_plein' => 500_000,
        // Part de rentabilité, et de finançabilité, quand l'EBE reste inconnu.
        'ebe_inconnu' => 0.3,
        // Sans prix demandé : prix estimé = EBE × ce multiple, la finançabilité est calculée sur cette estimation.
        'multiple_ebe_defaut' => 5,
        // « prix_inconnu » : seulement quand le prix ET l'EBE sont inconnus.
        'part_financement' => ['oui' => 1.0, 'limite' => 0.5, 'non' => 0.0, 'prix_inconnu' => 0.75],
        // Zone inconnue (annonce sans département).
        'zone_inconnue' => 0.5,
        // Note maximale quand l'EBE et le CA sont tous deux inconnus (coquille sans données).
        'plafond_sans_chiffres' => 50,
        // Mes décisions récentes (« Étudier », « Pas intéressé ») données en exemples à la fiche.
        'exemples_max' => 10,
        'cout_estime_tri_usd' => 0.005,
        'cout_estime_fiche_usd' => 0.05,
    ],

    // Part des points de chaque critère selon la valeur (1 = tous les points).
    'coef_secteur' => ['agroalimentaire' => 1.0, 'loisirs' => 0.6, 'autre' => 0.4],
    'coef_zone' => ['prioritaire' => 1.0, 'secondaire' => 0.6, 'hors_zone' => 0.3],

    // Un EBE issu d'une fouille compte moins qu'un EBE publié.
    // Comptes de plus de « ebe_age_max_ans » : EBE affiché avec son exercice, mais inconnu pour le filtre
    // et la fouille, et compté comme un EBE de fouille.
    'coef_ebe' => ['comptes_publies' => 1.0, 'annonce' => 0.9, 'fouille' => 0.7, 'comptes_anciens' => 0.7],
    'ebe_age_max_ans' => 3,

    /* ---------- Alertes et résumés (étape 6) ---------- */

    // Bot Telegram « Lucan Rachats » : réservé à Guillaume (même identifiant que le bot de l'assistant par défaut).
    // Le secret du webhook est dérivé de APP_KEY : rien d'autre à mettre dans le .env que le jeton.
    'telegram' => [
        'token' => env('RACHATS_BOT_TOKEN'),
        'allowed_user_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('RACHATS_ALLOWED_USER_IDS', env('TELEGRAM_OWNER_ID', '')))))),
    ],

    'alertes' => [
        // Entreprise en difficulté avec date limite d'offre : alerte immédiate à partir de ce score.
        'score_min_difficulte' => 70,
        // Fouille automatique dont la fourchette basse d'EBE atteint ce montant, sur une cible de cette zone.
        'fouille_ebe_min' => 200_000,
        'fouille_zone' => 'prioritaire',
        'top_resume' => 5,
    ],

    // Passage quotidien (06:30), résumé quotidien (07:45) et hebdomadaire (lundi 08:00). Désactivé tant que
    // RACHATS_PLANIFICATION n'est pas à true dans le .env.
    'planification' => (bool) env('RACHATS_PLANIFICATION', false),

    /* ---------- Enrichissement (étape 3) ---------- */

    'enrichissement' => [
        // Comptes publiés (INPI + BCE, Licence Ouverte) : CA, EBE, résultat, endettement par exercice.
        'ratios_url' => 'https://data.economie.gouv.fr/api/explore/v2.1/catalog/datasets/ratios_inpi_bce/records',
        'exercices' => 3,
        // Procédures collectives passées : BODACC relu sur ce nombre d'années.
        'procedures_annees' => 10,
        // Dernier dépôt des comptes publié au BODACC plus ancien : « comptes non déposés ou déposés en retard ».
        'depot_comptes_retard_mois' => 18,
        // Site officiel trouvé par le grand modèle avec la recherche web ; une seule page d'accueil lue ensuite.
        'recherches_web_max' => 2,
        'cout_estime_site_usd' => 0.05,
        // Site cherché seulement dans ces secteurs, et en secteur « autre » si l'EBE connu atteint ce montant.
        // Jamais pour une annonce anonyme (sans SIREN).
        'site_secteurs' => ['agroalimentaire', 'loisirs'],
        'site_ebe_min_autre' => 200_000,
        // Pages d'annuaires et de registres : jamais retenues comme site de l'entreprise.
        'domaines_exclus' => [
            'societe.com', 'pappers.fr', 'infogreffe.fr', 'verif.com', 'manageo.fr', 'annuaire-entreprises.data.gouv.fr',
            'bodacc.fr', 'linkedin.com', 'facebook.com', 'instagram.com', 'pagesjaunes.fr', 'kompass.com',
            'corporama.com', 'societeinfo.com', 'score3.fr', 'lefigaro.fr', 'entreprises.lefigaro.fr', 'b-reputation.com',
        ],
    ],

    /* ---------- Budget IA ---------- */

    // Plafond mensuel, fouilles comprises : pause et message Telegram avant dépassement.
    'max_usd_par_mois' => 15,
    // Avertissement sur le bot Lucan Rachats à ce pourcentage du budget (un seul par mois).
    'budget_avertissement_pct' => 80,

    // Tarifs publics en dollars par million de tokens (entrée, sortie), et par recherche web
    // (platform.claude.com/docs/en/about-claude/pricing, lus le 01/12/2026). Haiku 5.5 : tarif plus
    // élevé pour un prompt de plus de 100 000 tokens.
    'prix_modeles' => [
        'claude-haiku-5-5' => [0.10, 0.50],
        'claude-sonnet-5-5' => [2.00, 10.00],
    ],
    'prix_modeles_long_prompt' => [
        'claude-haiku-5-5' => ['au_dela' => 100_000, 'prix' => [0.50, 2.50]],
    ],
    'prix_recherche_web' => 0.01,

    /* ---------- Liste de surveillance ---------- */

    // Alerte immédiate à toute publication BODACC, annonce de cession ou changement de dirigeant.
    // SIREN validés par Guillaume le 01/12/2026. Les ajouts par /surveiller vont en base.
    'surveillance' => [
        '842463663' => 'Apéro Team (ex-Lucan Pro, marque Olive et Marius)',
        '321630782' => 'Biovence (holding d\'Apéro Team, pâtes)',
        '448199877' => 'Ateliers Bio de Provence',
        '833908130' => 'La Compagnie Bio de Provence (Le Potager Bio)',
        '620200634' => 'KROMA SA (KROMA Sérigraphie)',

        // Tapenade et produits apéritifs provençaux, France entière.
        '499664464' => 'Le Comptoir de Mathilde',
        '801423096' => 'Conserveries Provençales Cabanon',
        '062805585' => 'CEPASCO (condiments)',
        '352826408' => 'Tropic Apéro',
        '321774648' => 'Les Mets de Provence',
        '315270637' => 'Ets Jean Martin',
        '502734668' => 'Maison Bremond 1830',
        '319689329' => 'Confit de Provence',
        '393342993' => 'Meditea',
        '377220124' => 'Olives Arnaud',
        '914922620' => 'La Cuisine Provençale',
        '316203942' => 'Le Coq Noir',
        '378852438' => 'Conserverie Raynaud',
        '347612160' => 'Provence Olives',
        '411039373' => 'Les Délices de l\'Olivier',
        '610100943' => 'Ets Brunel, confiserie d\'olives',
        '006450043' => 'SOFALIP',
        '612680272' => 'Comolive',
        '342790771' => 'Terre & Mer Production',
        '382895274' => 'Terra Provence',
        '531736627' => 'SN Conserveries Provençales',
        '442762647' => 'Quai Sud',
        '834688095' => 'Foricher – Pays de Provence',
        // Les Délices du Luberon : boutique exploitée par Ets Msica, holding Msica Holding (qui préside aussi Meditea).
        '414687210' => 'Ets Msica (boutique Les Délices du Luberon)',
        '822234787' => 'Msica Holding (Les Délices du Luberon, Meditea)',
    ],

    // Mention affichée avec chaque publication ou alerte sur ces sociétés.
    'surveillance_notes' => [
        '801423096' => 'à surveiller de près (pertes, dirigeant âgé)',
        '315270637' => 'à surveiller de près (pertes, dirigeant âgé)',
    ],
];
