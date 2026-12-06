<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\GeolocatedObjectDefinition;
use App\Entity\MapDefinition;
use App\Form\GeolocatedObjectType;
use App\Form\Model\GeolocatedObjectSettings;
use App\Repository\MapDefinitionRepository;
use App\Service\GeolocationSourceTester;
use App\Validator\CoordinateJsonPathRequirements;
use App\Validator\GeolocatedObjectUrlRequirements;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\KeyManagement\Exception\ExceptionInterface as KeyManagementExceptionInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Validator\ValidatorInterface;

class AdministrationGeolocationSourceTestController extends AbstractController
{
    private const string FORM_NAME = 'geolocated_object';

    public function __construct(
        private readonly MapDefinitionRepository $mapDefinitionRepository,
        private readonly GeolocationSourceTester $geolocationSourceTester,
        private readonly ValidatorInterface $validator,
        #[Target('geolocation_source_test.limiter')]
        private readonly RateLimiterFactoryInterface $geolocationSourceTestLimiter,
    ) {
    }

    #[Route('/admin/maps/{id}/objects/source-test', name: 'admin_map_geolocated_object_source_test_new', requirements: ['id' => '\d+'], defaults: ['objectId' => null], methods: ['POST'], priority: 1)]
    #[Route('/admin/maps/{id}/objects/{objectId}/source-test', name: 'admin_map_geolocated_object_source_test_edit', requirements: ['id' => '\d+', 'objectId' => '\d+'], methods: ['POST'], priority: 1)]
    public function __invoke(int $id, ?int $objectId, Request $request): Response
    {
        if (!$this->isCsrfTokenValid(self::FORM_NAME, $this->readSubmittedCsrfToken($request))) {
            return $this->renderErrorMessages(['Le formulaire a expiré. Rechargez la page et recommencez.'], Response::HTTP_FORBIDDEN);
        }

        $storedGeolocatedObject = null;
        if (null === $objectId) {
            $mapDefinition = $this->mapDefinitionRepository->find($id);
            if (!$mapDefinition instanceof MapDefinition) {
                throw $this->createNotFoundException();
            }
            $geolocatedObjectSettings = GeolocatedObjectSettings::forNewObject($mapDefinition);
        } else {
            try {
                $storedGeolocatedObject = $this->mapDefinitionRepository->findGeolocatedObjectOfMap($id, $objectId);
            } catch (KeyManagementExceptionInterface|ValueNotConvertible) {
                return $this->renderErrorMessages(['Les paramètres enregistrés de cet objet n\'ont pas pu être déchiffrés : le test est impossible.'], Response::HTTP_UNPROCESSABLE_ENTITY);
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

        $this->createForm(GeolocatedObjectType::class, $geolocatedObjectSettings)->handleRequest($request);

        if (true === $geolocatedObjectSettings->sourceType?->isSandboxEnabled()) {
            return $this->renderErrorMessages(['La simulation n\'appelle aucune source : il n\'y a rien à tester.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $violationMessages = [
            ...$this->listViolationMessages($geolocatedObjectSettings->url, new GeolocatedObjectUrlRequirements()),
            ...$this->listViolationMessages($geolocatedObjectSettings->latitudeJsonPath, new CoordinateJsonPathRequirements()),
            ...$this->listViolationMessages($geolocatedObjectSettings->longitudeJsonPath, new CoordinateJsonPathRequirements()),
        ];
        if ([] !== $violationMessages) {
            return $this->renderErrorMessages(array_values(array_unique($violationMessages)), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $result = $this->geolocationSourceTester->testSource(
            $mapDefinition->getName(),
            $storedGeolocatedObject?->getName(),
            (string) $geolocatedObjectSettings->url,
            $geolocatedObjectSettings->toQueryParameterValues($storedGeolocatedObject?->getQueryParameters()) ?? [],
            (string) $geolocatedObjectSettings->latitudeJsonPath,
            (string) $geolocatedObjectSettings->longitudeJsonPath,
        );

        return $this->render('admin/geolocated_object/_source_test_result.html.twig', ['result' => $result, 'errorMessages' => []]);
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

    /**
     * @return list<string>
     */
    private function listViolationMessages(mixed $value, Constraint $constraint): array
    {
        $messages = [];
        foreach ($this->validator->validate($value, $constraint) as $violation) {
            $messages[] = (string) $violation->getMessage();
        }

        return $messages;
    }

    private function renderRateLimitRefusal(\DateTimeImmutable $retryAfter): Response
    {
        $secondsBeforeRetry = max(1, $retryAfter->getTimestamp() - time());
        $secondsLabel = 1 === $secondsBeforeRetry ? '1 seconde' : $secondsBeforeRetry . ' secondes';

        $response = $this->renderErrorMessages([sprintf('Trop de tests en une minute. Réessayez dans %s.', $secondsLabel)], Response::HTTP_TOO_MANY_REQUESTS);
        $response->headers->set('Retry-After', (string) $secondsBeforeRetry);

        return $response;
    }

    /**
     * @param list<string> $errorMessages
     */
    private function renderErrorMessages(array $errorMessages, int $statusCode): Response
    {
        return $this->render(
            'admin/geolocated_object/_source_test_result.html.twig',
            ['result' => null, 'errorMessages' => $errorMessages],
            new Response(status: $statusCode),
        );
    }
}
