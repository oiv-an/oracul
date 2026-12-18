<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\CouncilService;
use App\Service\PersonaService;
use App\Service\ProxyClientService;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Main API controller for Oracul council simulation, persona builder, and voice I/O.
 */
#[Route('/api/council')]
final class CouncilController
{
    public function __construct(
        private readonly ProxyClientService $proxyClient,
        private readonly PersonaService $personaService,
        private readonly CouncilService $councilService,
    ) {}

    /**
     * Returns the preset personas, the chat models of the configured providers, the voices and
     * which optional features are configured (capabilities: web search, voice).
     */
    #[Route('/bootstrap', name: 'api_council_bootstrap', methods: ['POST'])]
    public function bootstrap(\App\Service\Keys\KeyRing $keys): JsonResponse
    {
        try {
            $models = $this->proxyClient->listChatModels();
            $presets = $this->personaService->getPresets();

            return new JsonResponse([
                'success' => true,
                'data' => [
                    'models' => $models,
                    'capabilities' => ['search' => $keys->exa() !== '' || $keys->parallel() !== '', 'voice'=>$keys->tts() !== null],
                    'presets' => $presets,
                    'spheres' => $this->personaService->getSpheres(),
                    'voices' => $this->personaService->getVoiceCatalog(),
                ],
            ]);
        } catch (\Throwable $e) {
            return new JsonResponse([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Researches and builds a custom persona card for any invited person/character.
     */
    #[Route('/persona/generate', name: 'api_council_persona_generate', methods: ['POST'])]
    public function generatePersona(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true) ?? [];
        $name = trim((string) ($body['name'] ?? ''));
        $helperModel = trim((string) ($body['model'] ?? ''));

        try {
            $persona = $this->personaService->buildCustomPersona($name, $helperModel);

            return new JsonResponse([
                'success' => true,
                'data' => [
                    'persona' => $persona,
                ],
            ]);
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse([
                'success' => false,
                'error' => $e->getMessage(),
            ], 400);
        } catch (\Throwable $e) {
            return new JsonResponse([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Executes a single seat's turn (Phase 1 independent view or Phase 2+ cross-critique verdict)
     * with live web search tool calling.
     */
    #[Route('/turn', name: 'api_council_turn', methods: ['POST'])]
    public function turn(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true) ?? [];

        try {
            $turnResult = $this->councilService->executeSeatTurn($body);

            return new JsonResponse([
                'success' => true,
                'data' => $turnResult,
            ]);
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse([
                'success' => false,
                'error' => $e->getMessage(),
            ], 400);
        } catch (\Throwable $e) {
            return new JsonResponse([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Live discussion bid: the seat decides to raise_hand / wait / pass with urgency and intent.
     */
    #[Route('/bid', name: 'api_council_bid', methods: ['POST'])]
    public function bid(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true) ?? [];

        try {
            $bid = $this->councilService->bidForFloor($body);

            return new JsonResponse([
                'success' => true,
                'data' => $bid,
            ]);
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse([
                'success' => false,
                'error' => $e->getMessage(),
            ], 400);
        } catch (\Throwable $e) {
            return new JsonResponse([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Generates the Oracle's final synthesis and action plan across all table opinions.
     */
    #[Route('/synthesize', name: 'api_council_synthesize', methods: ['POST'])]
    public function synthesize(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true) ?? [];

        try {
            $summary = $this->councilService->synthesizeCouncil($body);

            return new JsonResponse([
                'success' => true,
                'data' => $summary,
            ]);
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse([
                'success' => false,
                'error' => $e->getMessage(),
            ], 400);
        } catch (\Throwable $e) {
            return new JsonResponse([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Synthesizes MP3 audio for a council member's message via ElevenLabs TTS (needs a TTS key).
     */
    #[Route('/tts', name: 'api_council_tts', methods: ['POST'])]
    public function tts(Request $request): Response
    {
        $body = json_decode($request->getContent(), true) ?? [];
        $text = trim((string) ($body['text'] ?? ''));
        $voiceId = trim((string) ($body['voice_id'] ?? ''));
        $cacheOnly = (bool) ($body['cache_only'] ?? false);

        try {
            $mp3Bytes = $this->proxyClient->synthesizeSpeech($text, $voiceId, $cacheOnly);

            return new Response($mp3Bytes, 200, [
                'Content-Type' => 'audio/mpeg',
                'Content-Length' => (string) strlen($mp3Bytes),
                'Cache-Control' => 'no-store',
            ]);
        } catch (\OutOfBoundsException $e) {
            return new JsonResponse([
                'success' => false,
                'error' => $e->getMessage(),
            ], 404);
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse([
                'success' => false,
                'error' => $e->getMessage(),
            ], 400);
        } catch (\Throwable $e) {
            return new JsonResponse([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Transcribes voice input recorded from browser/WebApp microphone.
     */
    #[Route('/stt', name: 'api_council_stt', methods: ['POST'])]
    public function stt(Request $request): JsonResponse
    {
        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            return new JsonResponse([
                'success' => false,
                'error' => 'Valid audio file is required',
            ], 400);
        }

        try {
            // getMimeType() needs symfony/mime (not installed): trust the client type, strip codec params
            $mime = strtolower(trim(explode(';', (string) $file->getClientMimeType())[0]));
            if (!preg_match('#^(audio|video)/[a-z0-9.+-]+$#', $mime)) {
                $mime = 'audio/webm';
            }
            $name = (string) ($file->getClientOriginalName() ?: 'voice.webm');
            if (!preg_match('/^[\w.-]{1,64}\.(webm|ogg|oga|opus|m4a|mp4|mp3|wav)$/i', $name)) {
                $name = 'voice.webm';
            }

            $transcript = $this->proxyClient->transcribeAudio($file->getPathname(), $mime, $name);

            return new JsonResponse([
                'success' => true,
                'data' => [
                    'text' => $transcript,
                ],
            ]);
        } catch (\Throwable $e) {
            return new JsonResponse([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
