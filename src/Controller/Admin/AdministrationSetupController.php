<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\AdministrationSetupRefusalReason;
use App\Enum\EncryptionKeySetupRequirement;
use App\Exception\AdministrationSetupRefusedException;
use App\Form\AdministrationSetupType;
use App\Model\AdministrationSetupAddress;
use App\Model\AdministrationSetupRequirements;
use App\Model\PendingAdministrationSetup;
use App\Security\AdministrationSetupSession;
use App\Security\AdministratorUserProvider;
use App\Service\AdministrationSetup;
use App\Service\GeolocEncryptionKeyGenerator;
use LogicException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * AdministrationGateListener lets a request through only while the setup is open and the session holds the proof of its token.
 * The form is built for the requirements kept in the session, never for requirements read again at submission, so a key
 * shown in this browser is the key saved, or the page says it was not saved.
 */
class AdministrationSetupController extends AbstractController
{
    private const string ENCRYPTION_KEY_NOT_SAVED_NOTICE = "La clé de chiffrement affichée précédemment n'a pas été enregistrée\u{202F}: ne l'utilisez pas.";

    public function __construct(
        private readonly AdministrationSetup $administrationSetup,
        private readonly AdministrationSetupSession $administrationSetupSession,
        private readonly GeolocEncryptionKeyGenerator $geolocEncryptionKeyGenerator,
        private readonly AdministratorUserProvider $administratorUserProvider,
        private readonly Security $security,
    ) {
    }

    #[Route(AdministrationSetupAddress::PATH, name: 'admin_setup', methods: ['GET', 'POST'], priority: 1)]
    public function __invoke(Request $request): Response
    {
        $currentRequirements = $this->administrationSetup->requirements();
        if ($currentRequirements->isClosed()) {
            return $this->redirectToTheGateOfAClosedSetup();
        }

        $pendingSetup = $this->administrationSetupSession->findPendingSetup();
        if (null === $pendingSetup) {
            $pendingSetup = $this->startPendingSetup($currentRequirements, previouslyGeneratedEncodedEncryptionKey: null);
        }

        if (!$pendingSetup->requirements->equals($currentRequirements)) {
            $requirementsChangedNotice = AdministrationSetupRefusedException::describe(AdministrationSetupRefusalReason::RequirementsChanged);

            return $this->renderForChangedRequirements($request, $pendingSetup, $currentRequirements, $requirementsChangedNotice);
        }

        $setupForm = $this->createSetupForm($pendingSetup->requirements);
        $setupForm->handleRequest($request);

        if (!$setupForm->isSubmitted() || !$setupForm->isValid()) {
            return $this->renderSetupPage($setupForm, $pendingSetup, []);
        }

        try {
            $this->administrationSetup->complete(
                $pendingSetup->requirements,
                $this->findEncryptionKeyToSave($pendingSetup, $setupForm),
                $this->findPasswordToSave($pendingSetup->requirements, $setupForm),
                $request->getClientIp(),
            );
        } catch (AdministrationSetupRefusedException $refusedException) {
            return $this->renderAfterRefusal($request, $setupForm, $pendingSetup, $refusedException);
        }

        $this->administrationSetupSession->clear();

        if (!$pendingSetup->requirements->asksPassword) {
            $this->addFlash('success', "La clé de chiffrement est enregistrée. Connectez-vous avec le mot de passe de l'administration.");

            return $this->redirectToRoute('admin_login', [], Response::HTTP_SEE_OTHER);
        }

        $this->security->login($this->administratorUserProvider->loadUserByIdentifier(AdministratorUserProvider::ADMINISTRATOR_IDENTIFIER), 'form_login');
        $this->addFlash('success', "La configuration de l'administration est enregistrée.");

        return $this->redirectToRoute('admin_map_list', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * The gate tells the holder of a setup proof whether the key shown in this browser was saved, then sends it to the login page.
     */
    private function redirectToTheGateOfAClosedSetup(): Response
    {
        return $this->redirectToRoute('admin_setup', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * A key generated in this session is shown again rather than replaced, as long as it is still the key to save, or
     * once it is the key in use (a previous submission wrote the key but not the password hash).
     */
    private function startPendingSetup(AdministrationSetupRequirements $requirements, ?string $previouslyGeneratedEncodedEncryptionKey): PendingAdministrationSetup
    {
        $generatedEncodedEncryptionKey = match ($requirements->encryptionKeyRequirement) {
            EncryptionKeySetupRequirement::GenerateNew => $previouslyGeneratedEncodedEncryptionKey ?? $this->geolocEncryptionKeyGenerator->generateEncodedKey(),
            EncryptionKeySetupRequirement::NotNeeded => $this->keepOnlyTheKeyInUse($previouslyGeneratedEncodedEncryptionKey),
            EncryptionKeySetupRequirement::AskExisting,
            EncryptionKeySetupRequirement::UnusableKeyFile => null,
        };

        $pendingSetup = new PendingAdministrationSetup($requirements, $generatedEncodedEncryptionKey);
        $this->administrationSetupSession->storePendingSetup($pendingSetup);

        return $pendingSetup;
    }

    private function keepOnlyTheKeyInUse(?string $previouslyGeneratedEncodedEncryptionKey): ?string
    {
        if (null === $previouslyGeneratedEncodedEncryptionKey) {
            return null;
        }

        if (!$this->administrationSetup->isEncryptionKeyInUse($previouslyGeneratedEncodedEncryptionKey)) {
            return null;
        }

        return $previouslyGeneratedEncodedEncryptionKey;
    }

    private function renderForChangedRequirements(
        Request $request,
        PendingAdministrationSetup $previousPendingSetup,
        AdministrationSetupRequirements $currentRequirements,
        string $changeNotice,
    ): Response {
        $pendingSetup = $this->startPendingSetup($currentRequirements, $previousPendingSetup->generatedEncodedEncryptionKey);

        $setupNotices = [$changeNotice];
        $previouslyShownKeyIsDropped = null !== $previousPendingSetup->generatedEncodedEncryptionKey && null === $pendingSetup->generatedEncodedEncryptionKey;
        if ($previouslyShownKeyIsDropped) {
            $setupNotices[] = self::ENCRYPTION_KEY_NOT_SAVED_NOTICE;
        }

        $responseStatus = $request->isMethod('POST') ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK;

        return $this->renderSetupPage($this->createSetupForm($pendingSetup->requirements), $pendingSetup, $setupNotices, $responseStatus);
    }

    private function renderAfterRefusal(
        Request $request,
        FormInterface $setupForm,
        PendingAdministrationSetup $pendingSetup,
        AdministrationSetupRefusedException $refusedException,
    ): Response {
        $requirementsAfterRefusal = $this->administrationSetup->requirements();
        if ($requirementsAfterRefusal->isClosed()) {
            return $this->redirectToTheGateOfAClosedSetup();
        }

        if (!$pendingSetup->requirements->equals($requirementsAfterRefusal)) {
            return $this->renderForChangedRequirements($request, $pendingSetup, $requirementsAfterRefusal, $refusedException->getMessage());
        }

        $refusalError = new FormError($refusedException->getMessage());
        match ($refusedException->reason) {
            AdministrationSetupRefusalReason::InvalidEncryptionKey,
            AdministrationSetupRefusalReason::EncryptionKeyDoesNotDecryptStoredData => $this->findEncryptionKeyField($setupForm)->addError($refusalError),
            AdministrationSetupRefusalReason::RequirementsChanged,
            AdministrationSetupRefusalReason::AnotherSetupInProgress,
            AdministrationSetupRefusalReason::NothingWritten,
            AdministrationSetupRefusalReason::UnusableEncryptionKeyFile,
            AdministrationSetupRefusalReason::OnlyEncryptionKeyWritten => $setupForm->addError($refusalError),
        };

        return $this->renderSetupPage($setupForm, $pendingSetup, [], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * A generated key has no field: its refusal is shown on the whole form.
     */
    private function findEncryptionKeyField(FormInterface $setupForm): FormInterface
    {
        if (!$setupForm->has(AdministrationSetupType::EXISTING_ENCRYPTION_KEY_FIELD)) {
            return $setupForm;
        }

        return $setupForm->get(AdministrationSetupType::EXISTING_ENCRYPTION_KEY_FIELD);
    }

    private function findEncryptionKeyToSave(PendingAdministrationSetup $pendingSetup, FormInterface $setupForm): ?string
    {
        return match ($pendingSetup->requirements->encryptionKeyRequirement) {
            EncryptionKeySetupRequirement::NotNeeded,
            EncryptionKeySetupRequirement::UnusableKeyFile => null,
            EncryptionKeySetupRequirement::GenerateNew => $pendingSetup->generatedEncodedEncryptionKey
                ?? throw new LogicException('A setup that generates a key always keeps it in the session.'),
            EncryptionKeySetupRequirement::AskExisting => $this->readSubmittedString($setupForm, AdministrationSetupType::EXISTING_ENCRYPTION_KEY_FIELD),
        };
    }

    private function findPasswordToSave(AdministrationSetupRequirements $requirements, FormInterface $setupForm): ?string
    {
        if (!$requirements->asksPassword) {
            return null;
        }

        return $this->readSubmittedString($setupForm, AdministrationSetupType::PASSWORD_FIELD);
    }

    private function readSubmittedString(FormInterface $setupForm, string $fieldName): string
    {
        $submittedValue = $setupForm->get($fieldName)->getData();
        if (!is_string($submittedValue)) {
            throw new LogicException(sprintf('A valid setup form always holds the field "%s".', $fieldName));
        }

        return $submittedValue;
    }

    private function createSetupForm(AdministrationSetupRequirements $requirements): FormInterface
    {
        return $this->createForm(AdministrationSetupType::class, null, [
            'action' => $this->generateUrl('admin_setup'),
            'requirements' => $requirements,
        ]);
    }

    /**
     * @param list<string> $setupNotices
     */
    private function renderSetupPage(FormInterface $setupForm, PendingAdministrationSetup $pendingSetup, array $setupNotices, int $responseStatus = Response::HTTP_OK): Response
    {
        $generatedEncryptionKeyIsSaved = match ($pendingSetup->requirements->encryptionKeyRequirement) {
            EncryptionKeySetupRequirement::NotNeeded => true,
            EncryptionKeySetupRequirement::GenerateNew,
            EncryptionKeySetupRequirement::AskExisting,
            EncryptionKeySetupRequirement::UnusableKeyFile => false,
        };
        $setupFormIsShown = match ($pendingSetup->requirements->encryptionKeyRequirement) {
            EncryptionKeySetupRequirement::NotNeeded,
            EncryptionKeySetupRequirement::GenerateNew,
            EncryptionKeySetupRequirement::AskExisting => true,
            EncryptionKeySetupRequirement::UnusableKeyFile => false,
        };

        return $this->render('admin/setup/setup.html.twig', [
            'setupForm' => $setupForm,
            'setupFormIsShown' => $setupFormIsShown,
            'generatedEncodedEncryptionKey' => $pendingSetup->generatedEncodedEncryptionKey,
            'generatedEncryptionKeyIsSaved' => $generatedEncryptionKeyIsSaved,
            'setupNotices' => $setupNotices,
        ], new Response(status: $responseStatus));
    }
}
