<?php

/**
 * Public release history. Update this file and create a matching annotated Git tag
 * whenever a change is published.
 */
return [
    'current' => '1.27.2',
    'releases' => [
        [
            'version' => '1.27.2',
            'date' => '2026-12-24',
            'summary' => 'La roue démarre à un tour par seconde et ralentit progressivement jusqu’à l’arrêt exact au terme des dix minutes.',
        ],
        [
            'version' => '1.27.1',
            'date' => '2026-12-24',
            'summary' => 'Contournement du cache 404 de l’hébergement sur l’URL de synchronisation du tirage.',
        ],
        [
            'version' => '1.27.0',
            'date' => '2026-12-24',
            'summary' => 'Roue du tirage synchronisée pendant dix minutes, avec un segment par ticket, sélection persistée, compte à rebours et consignes de contact du gagnant.',
        ],
        [
            'version' => '1.26.0',
            'date' => '2026-12-24',
            'summary' => 'Tirage unique au premier passage après minuit le 25 décembre, notifications par e-mail, coffre accessible à tous les comptes non résolus et indices révélant le code complet plus fréquemment.',
        ],
        [
            'version' => '1.25.0',
            'date' => '2026-12-23',
            'summary' => 'Page 404 SurpriCase avec retour a l’accueil et easter egg du lutin.',
        ],
        [
            'version' => '1.24.0',
            'date' => '2026-12-23',
            'summary' => 'Apercu manuel du papier-indice avec la touche A pour les comptes proprietaire exclus du tirage.',
        ],
        [
            'version' => '1.23.1',
            'date' => '2026-12-20',
            'summary' => 'Le rapport d’erreur serveur capture désormais l’exception d’origine avant son traitement par Symfony.',
        ],
        [
            'version' => '1.23.0',
            'date' => '2026-12-20',
            'summary' => 'Les indices du coffre apparaissent dans le contenu avec une probabilite decroissante de 25 %, 20 %, 15 %, 10 %, puis 1 % apres chaque indice ouvert.',
        ],
        [
            'version' => '1.22.0',
            'date' => '2026-12-20',
            'summary' => 'Arret du jeu des tickets et coffre partage avec tentatives limitees, chances de tirage doublees et comptes proprietaire exclus. Calendriers offerts pour les deux comptes Matthieu.',
        ],
        [
            'version' => '1.21.1',
            'date' => '2026-12-11',
            'summary' => 'Compatibilite ajoutee avec les cles API Stripe restreintes sk et rk en mode test et Live.',
        ],
        [
            'version' => '1.21.0',
            'date' => '2026-12-10',
            'summary' => 'Prise en charge du mode Stripe Live, paiement accessible hors bêta et recharges IA Pro en paiement réel.',
        ],
        [
            'version' => '1.20.0',
            'date' => '2026-12-10',
            'summary' => 'Probabilite de gagner un ticket ajustee selon le nombre deja obtenus : 25 %, 20 %, 15 %, 10 % puis 1 %.',
        ],
        [
            'version' => '1.19.0',
            'date' => '2026-12-10',
            'summary' => 'Le ticket gagnant apparait immediatement apres le tirage et porte le nom « ticket de loterie ».',
        ],
        [
            'version' => '1.18.0',
            'date' => '2026-12-10',
            'summary' => 'Raccourci administrateur A pour afficher un ticket de démonstration sans ajouter de ticket réel au compte.',
        ],
        [
            'version' => '1.17.0',
            'date' => '2026-12-10',
            'summary' => 'Chaque page consultee donne 10 % de chance de voir apparaitre un ticket, place au hasard dans le contenu.',
        ],
        [
            'version' => '1.16.0',
            'date' => '2026-12-10',
            'summary' => 'Le jeu des tickets devient discret : un ticket autocollant apparait dans le texte, et certains doivent etre maintenus pour etre decollés.',
        ],
        [
            'version' => '1.15.3',
            'date' => '2026-12-09',
            'summary' => 'La popup du jeu conserve le lot secret et annonce simplement une belle surprise pour la personne tiree au sort.',
        ],
        [
            'version' => '1.15.2',
            'date' => '2026-12-09',
            'summary' => 'Ancienne attente avant la premiere boite, remplacee en v1.17.0 par un tirage effectue a chaque page consultee.',
        ],
        [
            'version' => '1.15.1',
            'date' => '2026-12-09',
            'summary' => 'Accueil simplifie : les details du jeu apparaissent seulement apres ouverture de la boite.',
        ],
        [
            'version' => '1.15.0',
            'date' => '2026-12-09',
            'summary' => 'Le compte a rebours de la premiere boite demarre a l arrivee sur l accueil : delai aleatoire de 22 min 30 a 23 min et annulation si la page est quittee avant la chute.',
        ],
        [
            'version' => '1.14.0',
            'date' => '2026-12-09',
            'summary' => 'Ajout du bouton d activation vocale dans le pied de page et annonce 30 secondes avant le parachutage.',
        ],
        [
            'version' => '1.13.0',
            'date' => '2026-12-09',
            'summary' => 'Ajout du jeu des tickets de Noel : boite horaire des 22 h 25, ticket conserve et recuperable apres son atterrissage.',
        ],
        [
            'version' => '1.12.0',
            'date' => '2026-12-09',
            'summary' => 'Ajout du remerciement des bêta-testeurs : code MERCI25 à 20 %, réinitialisation de leurs paiements de test et retrait du programme après envoi du courriel.',
        ],
        [
            'version' => '1.11.0',
            'date' => '2026-12-09',
            'summary' => 'Harmonisation des paiements individuels et groupés : code promotionnel, informations de facturation gérées par SurpriCase et limite d’utilisation par compte.',
        ],
        [
            'version' => '1.10.0',
            'date' => '2026-12-09',
            'summary' => 'Gestion interne des codes promotionnels : remise sur le calendrier le moins cher ou sur toute la commande, usage unique et restriction aux beta-testeurs.',
        ],
        [
            'version' => '1.9.0',
            'date' => '2026-12-08',
            'summary' => 'Les bêta-testeurs acceptés disposant d’un calendrier Pro peuvent tester les recharges IA via Stripe test, avec commission affichée et retrait des crédits de test lors de la réinitialisation.',
        ],
        [
            'version' => '1.8.0',
            'date' => '2026-12-07',
            'summary' => 'Ajout de la suppression définitive des calendriers avec confirmation, ajustement sécurisé des commandes impayées et retrait du bouton trompeur de modification de sélection.',
        ],
        [
            'version' => '1.7.2',
            'date' => '2026-12-07',
            'summary' => 'L’adresse de facturation n’est plus obligatoire dans Stripe Checkout ; SurpriCase la recueille déjà avant le paiement.',
        ],
        [
            'version' => '1.7.1',
            'date' => '2026-12-07',
            'summary' => 'La mise à jour depuis l’administration installe maintenant les dépendances Composer avant de vider le cache.',
        ],
        [
            'version' => '1.7.0',
            'date' => '2026-12-07',
            'summary' => 'Ajout des alertes e-mail privées pour les erreurs serveur, avec limitation des notifications répétées et désactivation du mode debug public.',
        ],
        [
            'version' => '1.6.0',
            'date' => '2026-12-07',
            'summary' => 'Ajout du récapitulatif et des confirmations de paiement par e-mail, de l’historique des paiements et de rubriques d’administration séparées, avec gestion des bêta-testeurs.',
        ],
        [
            'version' => '1.5.0',
            'date' => '2026-12-06',
            'summary' => 'Ajout de la version visible dans le pied de page et du journal des modifications.',
        ],
        [
            'version' => '1.4.0',
            'date' => '2026-12-06',
            'summary' => 'Préparation du paiement Stripe en mode test et correction de l’ajout de photos dans les cases.',
        ],
        [
            'version' => '1.3.0',
            'date' => '2026-12-04',
            'summary' => 'Ajout de la connexion persistante pendant cinq jours et de l’espace des calendriers reçus.',
        ],
        [
            'version' => '1.2.0',
            'date' => '2026-11-30',
            'summary' => 'Ajout des outils IA et de leurs crédits, des invitations programmées, de plusieurs photos par case et de l’aperçu des newsletters.',
        ],
        [
            'version' => '1.1.1',
            'date' => '2026-11-22',
            'summary' => 'Correction de l’orthographe du nom SurpriCase dans le site et les e-mails.',
        ],
        [
            'version' => '1.1.0',
            'date' => '2026-11-17',
            'summary' => 'Ajout des comptes, de la newsletter, de son interface d’administration et du guide d’utilisation.',
        ],
        [
            'version' => '1.0.0',
            'date' => '2026-11-05',
            'summary' => 'Première version du projet SurpriCase.',
        ],
    ],
];
