<?php

declare(strict_types=1);

namespace App\Shared\Interface\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Sends the Cast receiver directory URL to its static entry document. */
final readonly class CastReceiverController
{
    #[Route('/cast-receiver', name: 'cast_receiver_entry', methods: ['GET'])]
    #[Route('/cast-receiver/', name: 'cast_receiver_directory', methods: ['GET'])]
    public function entry(Request $request): RedirectResponse
    {
        return new RedirectResponse('/cast-receiver/index.html', 302, ['Cache-Control' => 'no-store']);
    }
}
