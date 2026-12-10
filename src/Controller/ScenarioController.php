<?php

declare(strict_types=1);

namespace App\Controller;

use App\Core\Config\WorkspaceLoader;
use App\Core\Exception\MultiFakerException;
use App\Core\Runtime\Runner;
use App\Core\Runtime\RunRequest;
use App\Message\LoadScenario;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Browse the workspace, inspect a scenario plan, launch a run on the worker.
 */
final class ScenarioController extends AbstractController
{
    public function __construct(
        private readonly WorkspaceLoader $workspace,
        private readonly Runner $runner,
        #[Autowire(env: 'MULTI_FAKER_ENV')]
        private readonly string $defaultTarget,
    ) {
    }

    #[Route('/', name: 'scenario_index', methods: ['GET'])]
    public function index(): Response
    {
        $error = null;
        $apps = [];
        try {
            $apps = $this->workspace->apps();
        } catch (MultiFakerException $e) {
            $error = $e->getMessage();
        }

        return $this->render('scenario/index.html.twig', [
            'root' => $this->workspace->root(),
            'apps' => $apps,
            'scenarios' => $this->workspace->scenarioNames(),
            'environments' => $this->workspace->environmentNames(),
            'error' => $error,
        ]);
    }

    #[Route('/scenarios/{name}', name: 'scenario_show', methods: ['GET'])]
    public function show(string $name, Request $request): Response
    {
        $target = $request->query->getString('target', $this->defaultTarget);
        $run = null;
        $error = null;
        try {
            $run = $this->runner->prepare(new RunRequest($name, $target, dryRun: true));
        } catch (MultiFakerException $e) {
            $error = $e->getMessage();
        }

        return $this->render('scenario/show.html.twig', [
            'name' => $name,
            'target' => $target,
            'environments' => $this->workspace->environmentNames(),
            'run' => $run,
            'error' => $error,
        ]);
    }

    #[Route('/scenarios/{name}/runs', name: 'scenario_run', methods: ['POST'])]
    public function run(string $name, Request $request, MessageBusInterface $bus): RedirectResponse
    {
        $target = $request->request->getString('target', $this->defaultTarget);
        if (!$this->isCsrfTokenValid('run_scenario', $request->request->getString('_csrf_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $seed = $request->request->getString('seed');
        $dryRun = $request->request->getBoolean('dry_run');
        // The ledger stores the seed in a 32-bit column.
        if ('' !== $seed && (1 !== preg_match('/^\d{1,10}$/', $seed) || (int) $seed > 2147483647)) {
            $this->addFlash('error', 'The seed must be a whole number from 0 to 2147483647.');

            return $this->redirectToRoute('scenario_show', ['name' => $name, 'target' => $target]);
        }
        $seed = '' === $seed ? null : (int) $seed;

        // Errors found here would otherwise only reach the worker log: the run is not recorded yet.
        try {
            $this->runner->prepare(new RunRequest($name, $target, $seed, dryRun: $dryRun));
        } catch (MultiFakerException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('scenario_show', ['name' => $name, 'target' => $target]);
        }

        $runId = Uuid::v7()->toRfc4122();
        $bus->dispatch(new LoadScenario($name, $target, $seed, null, $dryRun, $runId));
        $this->addFlash('success', \sprintf('Run of "%s" into "%s" queued.', $name, $target));

        return $this->redirectToRoute('run_show', ['id' => $runId]);
    }
}
