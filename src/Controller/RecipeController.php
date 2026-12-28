<?php

namespace App\Controller;

use App\Entity\Recipe;
use App\Community\CommunityPublicationType;
use App\Service\Community\CommunityPublicationService;
use App\Entity\RecipeView;
use App\Entity\User;
use App\Form\RecipeType;
use App\Pagination\PaginatedResult;
use App\Repository\RecipeRepository;
use App\Repository\RecipeViewRepository;
use App\Service\CurrentUserProfileProvider;
use App\Service\Recipe\DiscordRecipeShareFormatter;
use App\Service\Recipe\RecipeIngredientMatcher;
use Doctrine\ORM\EntityManagerInterface;
use App\Service\Achievement\AchievementService;
use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Component\Asset\Packages;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\UrlHelper;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\SluggerInterface;

#[Route('/recipes')]
final class RecipeController extends AbstractController
{
    #[Route('', name: 'app_recipe_index', methods: ['GET'])]
    public function index(
        Request $request,
        RecipeRepository $recipeRepository,
        CurrentUserProfileProvider $currentUserProfileProvider,
    ): Response {
        $authorFilter = trim($request->query->getString('author'));
        $publicationDateFilter = $this->parsePublicationDateFilter(
            $request->query->getString('publicationDate'),
        );
        $vegetarianFilter = $request->query->getBoolean('vegetarian');
        $veganFilter = $request->query->getBoolean('vegan');
        $glutenFreeFilter = $request->query->getBoolean('glutenFree');
        $requiredIngredientFilters = $this->sanitizeIngredientFilters(
            $request->query->all('includeIngredients'),
        );
        $excludedIngredientFilters = $this->sanitizeIngredientFilters(
            $request->query->all('excludeIngredients'),
        );
        $ingredientMatchingMode = $request->query->getString('ingredientMode') === RecipeIngredientMatcher::MATCH_ANY
            ? RecipeIngredientMatcher::MATCH_ANY
            : RecipeIngredientMatcher::MATCH_ALL;

        return $this->render('recipe/index.html.twig', [
            'communityRecipesPagination' => $recipeRepository->paginatePublished(
                $request->query->getInt('communityPage', 1),
                PaginatedResult::DEFAULT_ITEMS_PER_PAGE,
                $authorFilter,
                $publicationDateFilter,
                $vegetarianFilter,
                $veganFilter,
                $glutenFreeFilter,
                $requiredIngredientFilters,
                $excludedIngredientFilters,
                $ingredientMatchingMode,
            ),
            'personalRecipesPagination' => $recipeRepository->paginateForProfile(
                $currentUserProfileProvider->getRequiredProfile(),
                $request->query->getInt('minePage', 1),
                PaginatedResult::DEFAULT_ITEMS_PER_PAGE,
            ),
            'activeRecipeTab' => $request->query->getString('tab') === 'mine' ? 'mine' : 'community',
            'recipeFilters' => [
                'author' => $authorFilter,
                'publicationDate' => $publicationDateFilter?->format('Y-m-d') ?? '',
                'vegetarian' => $vegetarianFilter,
                'vegan' => $veganFilter,
                'glutenFree' => $glutenFreeFilter,
                'includeIngredients' => $requiredIngredientFilters,
                'excludeIngredients' => $excludedIngredientFilters,
                'ingredientMode' => $ingredientMatchingMode,
            ],
        ]);
    }

    #[Route('/mine', name: 'app_recipe_manage', methods: ['GET'])]
    public function manage(): Response
    {
        return $this->redirectToRoute('app_recipe_index', ['tab' => 'mine']);
    }

    #[Route('/new', name: 'app_recipe_new', methods: ['GET', 'POST'])]
    #[Route('/{id}/edit', name: 'app_recipe_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function createOrEdit(
        Request $request,
        EntityManagerInterface $entityManager,
        AchievementService $achievementService,
        CurrentUserProfileProvider $currentUserProfileProvider,
        SluggerInterface $slugger,
        ?Recipe $recipe = null,
    ): Response {
        $profile = $currentUserProfileProvider->getRequiredProfile();
        $isEditMode = $recipe !== null;

        if ($isEditMode && $recipe->getProfile() !== $profile) {
            throw $this->createNotFoundException();
        }

        if ($recipe === null) {
            $recipe = (new Recipe())->setProfile($profile);
        }

        $form = $this->createForm(RecipeType::class, $recipe);
        if (!$isEditMode) {
            $achievementService->addSubmissionKey($form);
        }
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var UploadedFile|null $uploadedPhoto */
            $uploadedPhoto = $form->get('photo')->getData();
            $recipe->touch();
            $entityManager->persist($recipe);
            $savedRecipeId = $achievementService->save(
                $recipe->getProfile()?->getUser(),
                $isEditMode ? [] : ['recipe-published'],
                $isEditMode ? null : 'recipes',
                $recipe->getId(...),
                submissionKey: $achievementService->submissionKey($form),
                beforeFlush: $uploadedPhoto === null ? null : fn () => $this->replaceRecipePhoto($recipe, $uploadedPhoto, $slugger),
            );
            $this->addFlash('success', $isEditMode ? 'La recette a été modifiée.' : 'La recette a été publiée.');

            return $this->redirectToRoute('app_recipe_show', ['id' => $savedRecipeId]);
        }

        return $this->render('recipe/form.html.twig', [
            'form' => $form,
            'recipe' => $recipe,
            'editMode' => $isEditMode,
        ]);
    }

    #[Route('/{id}', name: 'app_recipe_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(
        Recipe $recipe,
        CurrentUserProfileProvider $currentUserProfileProvider,
        RecipeViewRepository $recipeViewRepository,
        EntityManagerInterface $entityManager,
        DiscordRecipeShareFormatter $discordRecipeShareFormatter,
        Packages $assetPackages,
        UrlHelper $urlHelper,
        CommunityPublicationService $communityPublications,
    ): Response {
        $profile = $currentUserProfileProvider->getRequiredProfile();

        if ($recipe->getProfile() !== $profile && $recipeViewRepository->findOneBy(['recipe' => $recipe, 'profile' => $profile]) === null) {
            $entityManager->persist((new RecipeView())->setRecipe($recipe)->setProfile($profile));
            $entityManager->flush();
        }

        $absolutePhotoUrl = null;
        if ($recipe->getPhotoFilename() !== null) {
            $photoPath = $this->getRecipePhotoDirectory().DIRECTORY_SEPARATOR.$recipe->getPhotoFilename();
            if (is_file($photoPath)) {
                $absolutePhotoUrl = $urlHelper->getAbsoluteUrl(
                    $assetPackages->getUrl('uploads/recipes/'.$recipe->getPhotoFilename()),
                );
                if (!$this->isPubliclyReachableUrl($absolutePhotoUrl)) {
                    $absolutePhotoUrl = null;
                }
            }
        }

        $isOwner = $recipe->getProfile() === $profile;
        $author = $profile->getUser();
        $communityShare = $isOwner && $author !== null
            ? $communityPublications->preview($author, CommunityPublicationType::Recipe, (string) $recipe->getId())
            : null;

        return $this->render('recipe/show.html.twig', [
            'recipe' => $recipe,
            'isOwner' => $isOwner,
            'communityShare' => $communityShare,
            'discordShareMessages' => $discordRecipeShareFormatter->format($recipe, $absolutePhotoUrl),
        ]);
    }

    #[Route('/{id}/pdf', name: 'app_recipe_pdf', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function downloadPdf(Recipe $recipe, Request $request, SluggerInterface $slugger, AchievementService $achievementService): Response
    {
        $photoDataUri = null;
        if ($recipe->getPhotoFilename() !== null) {
            $photoPath = $this->getRecipePhotoDirectory().DIRECTORY_SEPARATOR.$recipe->getPhotoFilename();
            if (is_file($photoPath)) {
                $mimeType = mime_content_type($photoPath) ?: 'image/jpeg';
                $photoDataUri = sprintf('data:%s;base64,%s', $mimeType, base64_encode((string) file_get_contents($photoPath)));
            }
        }

        if ($photoDataUri === null) {
            $defaultIllustrationPath = (string) $this->getParameter('kernel.project_dir').'/public/images/recipe-default-illustration.svg';
            $photoDataUri = sprintf(
                'data:image/svg+xml;base64,%s',
                base64_encode((string) file_get_contents($defaultIllustrationPath)),
            );
        }

        $options = new Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $pdfDocument = new Dompdf($options);
        $pdfDocument->loadHtml($this->renderView('recipe/pdf.html.twig', [
            'recipe' => $recipe,
            'photoDataUri' => $photoDataUri,
            'pdfIcons' => $this->getRecipePdfIconDataUris(),
        ]));
        $pdfDocument->setPaper('A4');
        $pdfDocument->render();
        $pdfDocument->getCanvas()->page_text(
            500,
            814,
            'Page {PAGE_NUM} / {PAGE_COUNT}',
            $pdfDocument->getFontMetrics()->getFont('DejaVu Sans'),
            7,
            [0.29, 0.39, 0.35],
        );

        $response = new Response($pdfDocument->output(), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('attachment; filename="recette-%s.pdf"', strtolower($slugger->slug($recipe->getTitle())->toString())),
        ]);
        $user = $this->getUser();
        if ($user instanceof User && $this->isCsrfTokenValid('achievement-recipe-export-'.$recipe->getId(), $request->query->getString('_achievement'))) {
            $achievementService->browserOrExportAction($user, 'recipe-pdf');
        }

        return $response;
    }

    #[Route('/{id}/delete', name: 'app_recipe_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(
        Recipe $recipe,
        Request $request,
        CurrentUserProfileProvider $currentUserProfileProvider,
        EntityManagerInterface $entityManager,
        CommunityPublicationService $communityPublications,
    ): Response {
        if ($recipe->getProfile() !== $currentUserProfileProvider->getRequiredProfile()) {
            throw $this->createNotFoundException();
        }

        if (!$this->isCsrfTokenValid('delete-recipe-'.$recipe->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide.');
        }

        $photoFilename = $recipe->getPhotoFilename();
        $entityManager->getConnection()->transactional(function () use ($recipe, $entityManager, $communityPublications): void {
            $author = $recipe->getProfile()->getUser();
            if ($author !== null && $recipe->getId() !== null) {
                $communityPublications->removeForDeletedRecipe($author, $recipe->getId());
            }
            $entityManager->remove($recipe);
            $entityManager->flush();
        });
        if ($photoFilename !== null) {
            (new Filesystem())->remove($this->getRecipePhotoDirectory().DIRECTORY_SEPARATOR.$photoFilename);
        }
        $this->addFlash('success', 'La recette a été supprimée.');

        return $this->redirectToRoute('app_recipe_manage');
    }

    private function replaceRecipePhoto(Recipe $recipe, UploadedFile $uploadedPhoto, SluggerInterface $slugger): void
    {
        $photoDirectory = $this->getRecipePhotoDirectory();
        (new Filesystem())->mkdir($photoDirectory);
        $oldPhotoFilename = $recipe->getPhotoFilename();
        $safeTitle = strtolower($slugger->slug($recipe->getTitle())->toString()) ?: 'recette';
        $newPhotoFilename = sprintf('%s-%s.%s', $safeTitle, bin2hex(random_bytes(6)), $uploadedPhoto->guessExtension() ?: 'jpg');
        $uploadedPhoto->move($photoDirectory, $newPhotoFilename);
        $recipe->setPhotoFilename($newPhotoFilename);

        if ($oldPhotoFilename !== null) {
            (new Filesystem())->remove($photoDirectory.DIRECTORY_SEPARATOR.$oldPhotoFilename);
        }
    }

    private function getRecipePhotoDirectory(): string
    {
        return (string) $this->getParameter('kernel.project_dir').'/public/uploads/recipes';
    }

    private function isPubliclyReachableUrl(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '' || $host === 'localhost' || str_ends_with($host, '.localhost')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return !str_ends_with($host, '.local');
        }

        return filter_var(
            $host,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) !== false;
    }

    private function parsePublicationDateFilter(string $publicationDate): ?\DateTimeImmutable
    {
        if ($publicationDate === '') {
            return null;
        }

        $parsedDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $publicationDate);
        if (!$parsedDate instanceof \DateTimeImmutable || $parsedDate->format('Y-m-d') !== $publicationDate) {
            return null;
        }

        return $parsedDate;
    }

    /**
     * @param array<array-key, mixed> $ingredientFilters
     *
     * @return list<string>
     */
    private function sanitizeIngredientFilters(array $ingredientFilters): array
    {
        $sanitizedIngredientFilters = [];
        foreach ($ingredientFilters as $ingredientFilter) {
            if (!is_string($ingredientFilter)) {
                continue;
            }

            $ingredientName = mb_substr(trim($ingredientFilter), 0, 160);
            if ($ingredientName !== '') {
                $sanitizedIngredientFilters[mb_strtolower($ingredientName)] = $ingredientName;
            }
        }

        return array_slice(array_values($sanitizedIngredientFilters), 0, 10);
    }

    /** @return array<string, string> */
    private function getRecipePdfIconDataUris(): array
    {
        $iconDirectory = (string) $this->getParameter('kernel.project_dir').'/public/images/pdf';
        $iconNames = ['clock', 'pot', 'cutlery', 'basket', 'utensils', 'list', 'bulb'];
        $iconDataUris = [];

        foreach ($iconNames as $iconName) {
            $iconDataUris[$iconName] = sprintf(
                'data:image/svg+xml;base64,%s',
                base64_encode((string) file_get_contents($iconDirectory.'/'.$iconName.'.svg')),
            );
        }

        return $iconDataUris;
    }
}
