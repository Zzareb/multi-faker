<?php

declare(strict_types=1);

namespace App\Controller;

use App\Ledger\DbalRunLedger;
use App\Mercure\RunProgressPublisher;
use App\Message\ResumeRun;
use App\Message\TeardownRun;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Run history: progress (live through Mercure), resume and teardown.
 */
final class RunController extends AbstractController
{
    public function __construct(
        private readonly DbalRunLedger $ledger,
        private readonly MessageBusInterface $bus,
    ) {
    }

    #[Route('/runs', name: 'run_index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('run/index.html.twig', ['runs' => $this->ledger->recent()]);
    }

    #[Route('/runs/{id}', name: 'run_show', methods: ['GET'])]
    public function show(string $id): Response
    {
        return $this->render('run/show.html.twig', [
            'id' => $id,
            'run' => $this->ledger->find($id),
            'topic' => RunProgressPublisher::topic($id),
        ]);
    }

    #[Route('/runs/{id}/resume', name: 'run_resume', methods: ['POST'])]
    public function resume(string $id, Request $request): RedirectResponse
    {
        $this->checkToken($request);
        $this->bus->dispatch(new ResumeRun($id));
        $this->addFlash('success', 'Resume queued.');

        return $this->redirectToRoute('run_show', ['id' => $id]);
    }

    #[Route('/runs/{id}/teardown', name: 'run_teardown', methods: ['POST'])]
    public function teardown(string $id, Request $request): RedirectResponse
    {
        $this->checkToken($request);
        $this->bus->dispatch(new TeardownRun($id));
        $this->addFlash('success', 'Teardown queued: the run status changes to "torn down" when it is done.');

        return $this->redirectToRoute('run_show', ['id' => $id]);
    }

    private function checkToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid('run_scenario', $request->request->getString('_csrf_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }
}
