<?php

namespace App\Tests\Unit\Service;

use App\Entity\Recipe;
use App\Service\Recipe\DiscordRecipeShareFormatter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DiscordRecipeShareFormatterTest extends TestCase
{
    private DiscordRecipeShareFormatter $formatter;

    protected function setUp(): void
    {
        $this->formatter = new DiscordRecipeShareFormatter();
    }

    #[Test]
    public function shortRecipeWithPhotoFitsInOneMessageAndPreservesSectionOrder(): void
    {
        $recipe = $this->createRecipe()
            ->setIngredients([
                ['name' => 'Poulet', 'unit' => 'g', 'quantity' => 500],
                ['name' => 'Curry', 'unit' => 'cuillère à café', 'quantity' => 2],
            ])
            ->setSetupSteps(['Découper le poulet.'])
            ->setPreparationSteps(['Faire revenir le poulet.', 'Ajouter le curry.'])
            ->setTips(['Encore meilleur le lendemain.']);

        $messages = $this->formatter->format($recipe, 'https://weight.spychest.fr/uploads/recipes/poulet.jpg');

        self::assertCount(1, $messages);
        self::assertStringContainsString('https://weight.spychest.fr/uploads/recipes/poulet.jpg', $messages[0]);
        self::assertStringContainsString('500 g — Poulet', $messages[0]);
        self::assertStringContainsString('Mise en place', $messages[0]);
        self::assertStringContainsString('Astuces', $messages[0]);
        self::assertLessThan(strpos($messages[0], 'Mise en place'), strpos($messages[0], 'Ingrédients'));
        self::assertLessThan(strpos($messages[0], 'Préparation'), strpos($messages[0], 'Mise en place'));
        self::assertLessThan(strpos($messages[0], 'Astuces'), strpos($messages[0], 'Préparation'));
    }

    #[Test]
    public function optionalPhotoTipsAndSetupSectionsAreOmittedWhenAbsent(): void
    {
        $content = implode("\n", $this->formatter->format($this->createRecipe()));

        self::assertStringNotContainsString('http', $content);
        self::assertStringNotContainsString('Mise en place', $content);
        self::assertStringNotContainsString('Astuces', $content);
        self::assertStringContainsString('Préparation', $content);
    }

    #[Test]
    public function longRecipeIsSplitWithoutLosingOrReorderingElements(): void
    {
        $firstStep = 'PREMIERE_ETAPE '.str_repeat('mijoter doucement. ', 90);
        $secondStep = 'DEUXIEME_ETAPE '.str_repeat('remuer régulièrement. ', 90);
        $recipe = $this->createRecipe()->setPreparationSteps([$firstStep, $secondStep]);

        $messages = $this->formatter->format($recipe);
        $content = implode("\n", $messages);

        self::assertGreaterThan(1, count($messages));
        self::assertLessThan(strpos($content, 'DEUXIEME_ETAPE'), strpos($content, 'PREMIERE_ETAPE'));
        self::assertSame(1, substr_count($content, 'PREMIERE_ETAPE'));
        self::assertSame(1, substr_count($content, 'DEUXIEME_ETAPE'));
        $this->assertEveryMessageRespectsDiscordLimit($messages);
    }

    #[Test]
    public function veryLongRecipeCanRequireMoreThanTwoMessages(): void
    {
        $steps = [];
        for ($stepNumber = 1; $stepNumber <= 6; ++$stepNumber) {
            $steps[] = sprintf('REPERE_%d %s', $stepNumber, str_repeat('Une phrase complète. ', 90));
        }

        $messages = $this->formatter->format($this->createRecipe()->setPreparationSteps($steps));
        $content = implode("\n", $messages);

        self::assertGreaterThan(2, count($messages));
        for ($stepNumber = 1; $stepNumber <= 6; ++$stepNumber) {
            self::assertSame(1, substr_count($content, 'REPERE_'.$stepNumber));
        }
        $this->assertEveryMessageRespectsDiscordLimit($messages);
    }

    #[Test]
    public function oneExceptionalElementIsSafelySplitAtNaturalBoundaries(): void
    {
        $exceptionallyLongStep = 'DEBUT_EXCEPTIONNEL. '
            .str_repeat('Cette phrase doit rester lisible après le découpage. ', 80)
            .'FIN_EXCEPTIONNEL.';
        $messages = $this->formatter->format(
            $this->createRecipe()->setPreparationSteps([$exceptionallyLongStep]),
        );
        $content = implode("\n", $messages);

        self::assertGreaterThan(1, count($messages));
        self::assertSame(1, substr_count($content, 'DEBUT_EXCEPTIONNEL'));
        self::assertSame(1, substr_count($content, 'FIN_EXCEPTIONNEL'));
        self::assertStringContainsString('Préparation (suite)', $content);
        $this->assertEveryMessageRespectsDiscordLimit($messages);
    }

    private function createRecipe(): Recipe
    {
        return (new Recipe())
            ->setTitle('Poulet curry coco')
            ->setIngredients([
                ['name' => 'Poulet', 'unit' => 'g', 'quantity' => 500],
            ])
            ->setPreparationSteps(['Faire cuire le poulet.']);
    }

    /**
     * @param list<string> $messages
     */
    private function assertEveryMessageRespectsDiscordLimit(array $messages): void
    {
        foreach ($messages as $message) {
            self::assertLessThanOrEqual(DiscordRecipeShareFormatter::MAXIMUM_MESSAGE_LENGTH, mb_strlen($message));
        }
    }
}
