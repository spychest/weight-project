<?php

declare(strict_types=1);

namespace App\Service\Discovery;

final class DiscoveryCatalog
{
    public const FINAL_ACHIEVEMENT = 'discovery-completed';

    public const STAGES = [
        1 => 'À votre image',
        2 => 'Trouver sa direction',
        3 => 'Les premières habitudes',
        4 => 'Au-delà du poids',
    ];

    public const MISSIONS = [
        'nickname' => [1, 'Personnaliser son pseudo', 'app_profile_edit', 'nickname'],
        'avatar' => [1, 'Personnaliser son avatar', 'app_profile_edit', 'avatar'],
        'goal' => [2, 'Définir un objectif de poids', 'app_profile_edit', 'goal-defined'],
        'motivation' => [2, 'Ajouter une motivation personnelle', 'app_motivation_point_new', 'motivation'],
        'milestone' => [2, 'Définir un jalon intermédiaire', 'app_milestone_new', null],
        'weight' => [3, 'Enregistrer une pesée', 'app_weight_new', 'weights-1'],
        'meal' => [3, 'Enregistrer un repas', 'app_food_new', 'meals-1'],
        'drink' => [3, 'Enregistrer une boisson', 'app_drink_new', 'drinks-1'],
        'sleep' => [4, 'Enregistrer une période de sommeil', 'app_sleep_new', 'sleep-1'],
        'activity' => [4, 'Enregistrer une activité physique', 'app_activity_new', 'activities-1'],
        'checkin' => [4, 'Compléter un bilan quotidien', 'app_daily_checkin_new', 'checkins-1'],
    ];
}
