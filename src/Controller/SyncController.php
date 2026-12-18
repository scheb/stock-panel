<?php

declare(strict_types=1);

namespace App\Controller;

use App\Sync\PortfolioCsvParser;
use App\Sync\PortfolioSynchronizer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class SyncController extends AbstractController
{
    public function __construct(
        private readonly PortfolioCsvParser $csvParser,
        private readonly PortfolioSynchronizer $synchronizer,
    ) {
    }

    #[Route(path: '/sync', name: 'stock_sync', methods: ['GET', 'POST'])]
    public function syncAction(Request $request): Response
    {
        if ($request->isMethod('POST')) {
            $token = (string) $request->request->get('_token', '');
            if (!$this->isCsrfTokenValid('stock_sync', $token)) {
                $this->addFlash('error', 'Ungültiges CSRF-Token. Bitte versuche es erneut.');
                return $this->redirectToRoute('stock_sync');
            }

            $file = $request->files->get('csv_file');
            if (!$file instanceof UploadedFile || !$file->isValid()) {
                $this->addFlash('error', 'Bitte wähle eine gültige CSV-Datei aus.');
                return $this->redirectToRoute('stock_sync');
            }

            try {
                $positions = $this->csvParser->parseFile($file->getPathname());
                $changes = $this->synchronizer->sync($positions);
            } catch (\InvalidArgumentException|\RuntimeException $e) {
                $this->addFlash('error', $e->getMessage());
                return $this->redirectToRoute('stock_sync');
            }

            return $this->render('Sync/summary.html.twig', [
                'changes' => $changes,
            ]);
        }

        return $this->render('Sync/index.html.twig');
    }
}
