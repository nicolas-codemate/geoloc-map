<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Model\ConfigurationReplacementResult;
use Symfony\Component\HttpFoundation\Response;

/**
 * For an AbstractController that holds the ClockInterface in $clock.
 */
trait AnnouncesConfigurationReplacementTrait
{
    use NamesThePreviousStateBackupTrait;
    use WarnsWhenConfigurationBackupFailedTrait;

    /**
     * @param string      $replacedMessage                      e.g. La sauvegarde du 06/12/2026 10:00:00 a été restaurée : 2 cartes.
     * @param string|null $emptyConfigurationInformation        see addFlashesNamingThePreviousState()
     * @param string      $unreadableConfigurationWarningFormat see addFlashesNamingThePreviousState()
     */
    private function redirectAfterSuccessfulReplacement(
        ConfigurationReplacementResult $replacementResult,
        string $replacedMessage,
        string $route,
        ?string $emptyConfigurationInformation = null,
        string $unreadableConfigurationWarningFormat = self::UNREADABLE_PREVIOUS_STATE_WARNING_FORMAT,
    ): Response {
        // The preview that listed them is gone: each warning stays visible once the configuration is replaced, to be corrected in the administration.
        foreach ($replacementResult->analysisResult->warnings as $analysisWarning) {
            $this->addFlash('warning', sprintf('Avertissement : %s', $analysisWarning));
        }

        $this->addFlashesNamingThePreviousState(
            $replacedMessage,
            $replacementResult->getBeforeReplacementRecordingResult(),
            $emptyConfigurationInformation,
            $unreadableConfigurationWarningFormat,
        );
        $this->warnWhenConfigurationBackupFailed($replacementResult->getAfterReplacementRecordingResult());

        return $this->redirectToRoute($route, [], Response::HTTP_SEE_OTHER);
    }
}
