<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Form\ExpiredFormMessage;
use App\Model\BackupDestination;
use App\Service\BackupDestinationTester;
use App\Service\ConfiguredBackupDestinations;
use Closure;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\AutowireInline;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

class AdministrationBackupDestinationTestController extends AbstractController
{
    use DescribesTestRateLimitRefusalTrait;
    use RedirectsWithFlashTrait;

    /**
     * @param Closure(): ConfiguredBackupDestinations $configuredBackupDestinationsProvider
     */
    public function __construct(
        #[AutowireServiceClosure(ConfiguredBackupDestinations::class)]
        private readonly Closure $configuredBackupDestinationsProvider,
        private readonly BackupDestinationTester $backupDestinationTester,
        #[Target('backup_destination_test.limiter')]
        private readonly RateLimiterFactoryInterface $backupDestinationTestLimiter,
        #[AutowireInline(NativeClock::class)]
        private readonly ClockInterface $rateLimiterClock,
    ) {
    }

    #[Route('/admin/backups/destinations/{position}/test', name: 'admin_backup_destination_test', requirements: ['position' => '[1-9]\d{0,2}'], methods: ['POST'])]
    public function __invoke(int $position, Request $request): Response
    {
        $submittedToken = $request->getPayload()->getString('_token');
        if (!$this->isCsrfTokenValid('test-backup-destination-' . $position, $submittedToken)) {
            return $this->redirectWithFlash('error', ExpiredFormMessage::TEXT, 'admin_backups');
        }

        $destination = $this->findDestinationAtPosition($position) ?? throw $this->createNotFoundException();

        $administratorIdentifier = $this->getUser()?->getUserIdentifier() ?? throw $this->createAccessDeniedException();
        $rateLimit = $this->backupDestinationTestLimiter->create($administratorIdentifier)->consume();
        if (!$rateLimit->isAccepted()) {
            $secondsBeforeRetry = $this->computeSecondsBeforeRetry($rateLimit->getRetryAfter());

            return $this->redirectWithFlash('error', $this->describeTestRateLimitRefusal($secondsBeforeRetry), 'admin_backups');
        }

        $result = $this->backupDestinationTester->test($destination);

        $flashMessage = sprintf('Test de la destination %s. %s', $destination->getFrenchLabel(), $result->describeInFrench());

        return $this->redirectWithFlash($result->isSuccessful() ? 'success' : 'error', $flashMessage, 'admin_backups');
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
}
