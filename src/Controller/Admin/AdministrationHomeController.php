<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Repository\MapDefinitionRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class AdministrationHomeController extends AbstractController
{
    public function __construct(private readonly MapDefinitionRepository $mapDefinitionRepository)
    {
    }

    #[Route('/admin', name: 'admin_home', priority: 1)]
    public function __invoke(): Response
    {
        $mapListEntries = [];
        foreach ($this->mapDefinitionRepository->findMapSummaries() as $mapSummary) {
            $mapListEntries[] = [
                'summary' => $mapSummary,
                'publicUrl' => $this->generatePublicUrlOrNull($mapSummary['name']),
            ];
        }

        return $this->render('admin/map/list.html.twig', ['mapListEntries' => $mapListEntries]);
    }

    /**
     * A name imported from the configuration can be one the public route refuses (for example one containing "/").
     */
    private function generatePublicUrlOrNull(string $mapName): ?string
    {
        try {
            return $this->generateUrl('map', ['mapName' => $mapName], UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (InvalidParameterException) {
            return null;
        }
    }
}
