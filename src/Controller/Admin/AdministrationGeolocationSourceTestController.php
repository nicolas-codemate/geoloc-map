<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\GeolocatedObjectDefinition;
use App\Entity\MapDefinition;
use App\Form\ExpiredFormMessage;
use App\Form\GeolocatedObjectType;
use App\Form\Model\GeolocatedObjectSettings;
use App\Repository\MapDefinitionRepository;
use App\Service\GeolocationSourceTester;
use App\Service\MapAdministrationUrlGenerator;
use App\Twig\FormErrorSummary;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\Attribute\AutowireInline;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\KeyManagement\Exception\ExceptionInterface as KeyManagementExceptionInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class AdministrationGeolocationSourceTestController extends AbstractController
{
    use DescribesTestRateLimitRefusalTrait;

    private const string FRAGMENT_MARKER_HEADER = 'X-Geolocation-Source-Test-Fragment';

    private const string FORM_NAME = 'geolocated_object';

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly GeolocationSourceTester $geolocationSourceTester,
        private readonly ValidatorInterface $validator,
        #[Target('geolocation_source_test.limiter')]
        private readonly RateLimiterFactoryInterface $geolocationSourceTestLimiter,
        #[AutowireInline(NativeClock::class)]
        private readonly ClockInterface $rateLimiterClock,
    ) {
    }

    #[Route('/admin/maps/{mapName}/objects/source-test', name: 'admin_map_geolocated_object_source_test_new', requirements: ['mapName' => MapAdministrationUrlGenerator::MAP_NAME_ROUTE_REQUIREMENT], defaults: ['objectId' => null], methods: ['POST'], priority: 1)]
    #[Route('/admin/maps/{mapName}/objects/{objectId}/source-test', name: 'admin_map_geolocated_object_source_test_edit', requirements: ['mapName' => MapAdministrationUrlGenerator::MAP_NAME_ROUTE_REQUIREMENT, 'objectId' => '\d+'], methods: ['POST'], priority: 1)]
    public function __invoke(string $mapName, ?int $objectId, Request $request): Response
    {
        if (!$this->isCsrfTokenValid(self::FORM_NAME, $this->readSubmittedCsrfToken($request))) {
            return $this->renderErrorMessages([ExpiredFormMessage::TEXT], Response::HTTP_FORBIDDEN);
        }

        $mapDefinitionId = $this->mapDefinitionRepository->findMapIdByName($mapName);
        if (null === $mapDefinitionId) {
            throw $this->createNotFoundException();
        }

        $storedGeolocatedObject = null;
        if (null === $objectId) {
            $mapDefinition = $this->mapDefinitionRepository->find($mapDefinitionId);
            if (!$mapDefinition instanceof MapDefinition) {
                throw $this->createNotFoundException();
            }
            $geolocatedObjectSettings = GeolocatedObjectSettings::forNewObject($mapDefinition);
        } else {
            try {
                $storedGeolocatedObject = $this->mapDefinitionRepository->findGeolocatedObjectOfMap($mapDefinitionId, $objectId);
            } catch (KeyManagementExceptionInterface|ValueNotConvertible) {
                return $this->renderErrorMessages(['Les paramètres enregistrés de cet objet n\'ont pas pu être déchiffrés : le test est impossible.'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if (!$storedGeolocatedObject instanceof GeolocatedObjectDefinition) {
                throw $this->createNotFoundException();
            }
            $mapDefinition = $storedGeolocatedObject->getMapDefinition();
            $geolocatedObjectSettings = GeolocatedObjectSettings::fromGeolocatedObjectDefinition($mapDefinition, $storedGeolocatedObject);
        }

        $administratorIdentifier = $this->getUser()?->getUserIdentifier() ?? throw $this->createAccessDeniedException();
        $rateLimit = $this->geolocationSourceTestLimiter->create($administratorIdentifier)->consume();
        if (!$rateLimit->isAccepted()) {
            return $this->renderRateLimitRefusal($rateLimit->getRetryAfter());
        }

        $geolocatedObjectForm = $this->createForm(GeolocatedObjectType::class, $geolocatedObjectSettings, ['validation_groups' => false]);
        $geolocatedObjectForm->handleRequest($request);

        if ($geolocatedObjectSettings->isSandboxEnabled()) {
            return $this->renderErrorMessages(['La simulation n\'appelle aucune source : il n\'y a rien à tester.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $fieldErrors = $this->describeFieldErrors($geolocatedObjectForm, $geolocatedObjectSettings);
        if ([] !== $fieldErrors) {
            return $this->renderFragment(['fieldErrors' => $fieldErrors], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $result = $this->geolocationSourceTester->testSource(
            $mapDefinition->getName(),
            $storedGeolocatedObject?->getName(),
            (string) $geolocatedObjectSettings->getUrlOrNull(),
            $geolocatedObjectSettings->toQueryParameterValues($storedGeolocatedObject?->getQueryParameters()) ?? [],
            (string) $geolocatedObjectSettings->getLatitudeJsonPathOrNull(),
            (string) $geolocatedObjectSettings->getLongitudeJsonPathOrNull(),
        );

        return $this->renderFragment(['result' => $result], Response::HTTP_OK);
    }

    private function readSubmittedCsrfToken(Request $request): ?string
    {
        $submittedForm = $request->getPayload()->all()[self::FORM_NAME] ?? null;
        if (!is_array($submittedForm)) {
            return null;
        }

        $submittedToken = $submittedForm['_token'] ?? null;

        return is_string($submittedToken) ? $submittedToken : null;
    }

    private function renderRateLimitRefusal(\DateTimeImmutable $retryAfter): Response
    {
        $secondsBeforeRetry = $this->computeSecondsBeforeRetry($retryAfter);

        $response = $this->renderErrorMessages([$this->describeTestRateLimitRefusal($secondsBeforeRetry)], Response::HTTP_TOO_MANY_REQUESTS);
        $response->headers->set('Retry-After', (string) $secondsBeforeRetry);

        return $response;
    }

    /**
     * @return list<array{fieldId: string|null, text: string}>
     */
    private function describeFieldErrors(FormInterface $geolocatedObjectForm, GeolocatedObjectSettings $geolocatedObjectSettings): array
    {
        $formView = null;
        $fieldErrorsByKey = [];

        foreach ($this->validator->validate($geolocatedObjectSettings, groups: [GeolocatedObjectSettings::SOURCE_TEST_VALIDATION_GROUP]) as $violation) {
            $message = (string) $violation->getMessage();
            $propertyPath = $violation->getPropertyPath();

            if (!$geolocatedObjectForm->has($propertyPath)) {
                $fieldErrorsByKey[$message] = ['fieldId' => null, 'text' => $message];

                continue;
            }

            $formView ??= $geolocatedObjectForm->createView();
            $fieldView = $formView->children[$propertyPath];
            $text = FormErrorSummary::buildLabelPrefix($fieldView->vars['label']) . $message;
            $fieldErrorsByKey[$propertyPath . '|' . $message] = ['fieldId' => $fieldView->vars['id'], 'text' => $text];
        }

        return array_values($fieldErrorsByKey);
    }

    /**
     * @param list<string> $errorMessages
     */
    private function renderErrorMessages(array $errorMessages, int $statusCode): Response
    {
        return $this->renderFragment(['errorMessages' => $errorMessages], $statusCode);
    }

    /**
     * @param array<string, mixed> $templateParameters
     */
    private function renderFragment(array $templateParameters, int $statusCode): Response
    {
        $response = $this->render(
            'admin/geolocated_object/_source_test_result.html.twig',
            $templateParameters,
            new Response(status: $statusCode),
        );
        $response->headers->set(self::FRAGMENT_MARKER_HEADER, '1');

        return $response;
    }
}
