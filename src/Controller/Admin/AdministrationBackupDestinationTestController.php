<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Model\BackupDestination;
use App\Service\BackupDestinationTester;
use App\Service\ConfiguredBackupDestinations;
use Closure;
use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationBackupDestinationTestController extends AbstractController
{
    /**
     * @param Closure(): ConfiguredBackupDestinations $configuredBackupDestinationsProvider
     */
    public function __construct(
        #[AutowireServiceClosure(ConfiguredBackupDestinations::class)]
        private readonly Closure $configuredBackupDestinationsProvider,
        private readonly BackupDestinationTester $backupDestinationTester,
        #[Target('backup_destination_test.limiter')]
        private readonly RateLimiterFactoryInterface $backupDestinationTestLimiter,
    ) {
    }

    #[Route('/admin/backups/destinations/{position}/test', name: 'admin_backup_destination_test', requirements: ['position' => '[1-9]\d{0,2}'], methods: ['POST'], priority: 1)]
    public function __invoke(int $position, Request $request): Response
    {
        $submittedToken = $request->getPayload()->getString('_token');
        if (!$this->isCsrfTokenValid('test-backup-destination-' . $position, $submittedToken)) {
            $this->addFlash('error', 'Le test a été refusé : le formulaire a expiré. Recommencez.');

            return $this->redirectToRoute('admin_backups', [], Response::HTTP_SEE_OTHER);
        }

        $destination = $this->findDestinationAtPosition($position) ?? throw $this->createNotFoundException();

        $administratorIdentifier = $this->getUser()?->getUserIdentifier() ?? throw $this->createAccessDeniedException();
        $rateLimit = $this->backupDestinationTestLimiter->create($administratorIdentifier)->consume();
        if (!$rateLimit->isAccepted()) {
            $this->addFlash('error', $this->describeRateLimitRefusal($rateLimit->getRetryAfter()));

            return $this->redirectToRoute('admin_backups', [], Response::HTTP_SEE_OTHER);
        }

        $result = $this->backupDestinationTester->test($destination);

        $flashMessage = sprintf(
            'Test de la destination %s – %s – %s. %s',
            $destination->type->getFrenchLabel(),
            $destination->displayedHost,
            $destination->displayedPath,
            $result->describeInFrench(),
        );
        $this->addFlash($result->isSuccessful() ? 'success' : 'error', $flashMessage);

        return $this->redirectToRoute('admin_backups', [], Response::HTTP_SEE_OTHER);
    }

    private function findDestinationAtPosition(int $position): ?BackupDestination
    {
        foreach (($this->configuredBackupDestinationsProvider)()->resolve() as $destination) {
            if ($position === $destination->position) {
                return $destination;
            }
        }

        return null;
    }

    private function describeRateLimitRefusal(DateTimeImmutable $retryAfter): string
    {
        $secondsBeforeRetry = max(1, $retryAfter->getTimestamp() - time());
        $secondsLabel = 1 === $secondsBeforeRetry ? '1 seconde' : $secondsBeforeRetry . ' secondes';

        return sprintf('Trop de tests en une minute. Réessayez dans %s.', $secondsLabel);
    }
}
