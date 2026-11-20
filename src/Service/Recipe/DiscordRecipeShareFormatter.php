<?php

namespace App\Service\Recipe;

use App\Entity\Recipe;

final class DiscordRecipeShareFormatter
{
    public const MAXIMUM_MESSAGE_LENGTH = 2000;

    /**
     * @return list<string>
     */
    public function format(Recipe $recipe, ?string $absolutePhotoUrl = null): array
    {
        $introductoryParts = ['# 🍽️ '.$recipe->getTitle()];
        if ($absolutePhotoUrl !== null && $absolutePhotoUrl !== '') {
            $introductoryParts[] = $absolutePhotoUrl;
        }

        $messageBlocks = [implode("\n\n", $introductoryParts)];
        $messageBlocks = [
            ...$messageBlocks,
            ...$this->buildSectionChunks(
                '## 🛒 Ingrédients',
                array_map($this->formatIngredient(...), $recipe->getIngredients()),
                static fn (int $index): string => '- ',
            ),
            ...$this->buildSectionChunks(
                '## 🔪 Mise en place',
                $recipe->getSetupSteps(),
                static fn (int $index): string => '- ',
            ),
            ...$this->buildSectionChunks(
                '## 👨‍🍳 Préparation',
                $recipe->getPreparationSteps(),
                static fn (int $index): string => ($index + 1).'. ',
            ),
            ...$this->buildSectionChunks(
                '## 💡 Astuces',
                $recipe->getTips(),
                static fn (int $index): string => '- ',
            ),
        ];

        return $this->packBlocksIntoMessages($messageBlocks);
    }

    /**
     * @param list<string> $elements
     * @param callable(int): string $prefixProvider
     *
     * @return list<string>
     */
    private function buildSectionChunks(string $heading, array $elements, callable $prefixProvider): array
    {
        $elements = array_values(array_filter(
            array_map(static fn (string $element): string => trim($element), $elements),
            static fn (string $element): bool => $element !== '',
        ));

        if ($elements === []) {
            return [];
        }

        $continuedHeading = $heading.' (suite)';
        $sectionChunks = [];
        $currentHeading = $heading;
        $currentLines = [];

        foreach ($elements as $elementIndex => $element) {
            $firstPrefix = $prefixProvider($elementIndex);
            $continuationPrefix = str_repeat(' ', mb_strlen($firstPrefix)).'↳ ';
            $maximumTextLength = self::MAXIMUM_MESSAGE_LENGTH
                - mb_strlen($continuedHeading)
                - 1
                - mb_strlen($continuationPrefix);
            $elementParts = $this->splitTextNaturally($element, $maximumTextLength);

            foreach ($elementParts as $partIndex => $elementPart) {
                $prefix = $partIndex === 0 ? $firstPrefix : $continuationPrefix;
                $formattedLine = $prefix.$elementPart;
                $candidateLines = [...$currentLines, $formattedLine];
                $candidateChunk = $currentHeading."\n".implode("\n", $candidateLines);

                if (mb_strlen($candidateChunk) > self::MAXIMUM_MESSAGE_LENGTH) {
                    $sectionChunks[] = $currentHeading."\n".implode("\n", $currentLines);
                    $currentHeading = $continuedHeading;
                    $currentLines = [$formattedLine];

                    continue;
                }

                $currentLines = $candidateLines;
            }
        }

        if ($currentLines !== []) {
            $sectionChunks[] = $currentHeading."\n".implode("\n", $currentLines);
        }

        return $sectionChunks;
    }

    /**
     * @return list<string>
     */
    private function splitTextNaturally(string $text, int $maximumLength): array
    {
        $remainingText = trim(str_replace(["\r\n", "\r"], "\n", $text));
        $parts = [];

        while (mb_strlen($remainingText) > $maximumLength) {
            $candidate = mb_substr($remainingText, 0, $maximumLength + 1);
            $splitPosition = $this->findNaturalSplitPosition($candidate, $maximumLength);
            if ($splitPosition <= 0) {
                $splitPosition = $maximumLength;
            }

            $parts[] = rtrim(mb_substr($remainingText, 0, $splitPosition));
            $remainingText = ltrim(mb_substr($remainingText, $splitPosition));
        }

        if ($remainingText !== '') {
            $parts[] = $remainingText;
        }

        return $parts;
    }

    private function findNaturalSplitPosition(string $candidate, int $maximumLength): int
    {
        $minimumUsefulPosition = (int) floor($maximumLength * 0.5);

        foreach (["\n", '. ', '! ', '? ', '; ', ', ', ' '] as $separator) {
            $position = mb_strrpos($candidate, $separator, 0, 'UTF-8');
            if ($position !== false && $position >= $minimumUsefulPosition) {
                return $position + ($separator === ' ' ? 0 : mb_strlen(rtrim($separator)));
            }
        }

        return 0;
    }

    /**
     * @param list<string> $blocks
     *
     * @return list<string>
     */
    private function packBlocksIntoMessages(array $blocks): array
    {
        $messages = [];
        $currentMessage = '';

        foreach ($blocks as $block) {
            $separator = $currentMessage === '' ? '' : "\n\n";
            if (mb_strlen($currentMessage.$separator.$block) <= self::MAXIMUM_MESSAGE_LENGTH) {
                $currentMessage .= $separator.$block;

                continue;
            }

            if ($currentMessage !== '') {
                $messages[] = $currentMessage;
            }
            $currentMessage = $block;
        }

        if ($currentMessage !== '') {
            $messages[] = $currentMessage;
        }

        return $messages;
    }

    /**
     * @param array{name: string, unit: string, quantity: float|int|string} $ingredient
     */
    private function formatIngredient(array $ingredient): string
    {
        $quantity = $this->formatQuantity($ingredient['quantity']);
        $quantityAndUnit = trim($quantity.' '.trim($ingredient['unit']));

        return $quantityAndUnit === ''
            ? trim($ingredient['name'])
            : $quantityAndUnit.' — '.trim($ingredient['name']);
    }

    private function formatQuantity(float|int|string $quantity): string
    {
        if ($quantity === '') {
            return '';
        }

        if (!is_numeric($quantity)) {
            return trim($quantity);
        }

        return rtrim(rtrim(number_format((float) $quantity, 2, ',', ' '), '0'), ',');
    }
}
