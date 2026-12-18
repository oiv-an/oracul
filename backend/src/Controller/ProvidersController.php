<?php

declare(strict_types=1);
namespace App\Controller;

use App\Service\Keys\KeyRing;
use App\Service\Keys\ProviderVault;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * «Провайдеры» settings API, POST /api/providers/{action}:
 * - get      — the saved settings with every key blanked out;
 * - save     — validates them (KeyRing::normalize) and stores them in the encrypted vault; an empty
 *              key keeps the stored one while the provider URL is unchanged;
 * - test     — checks that the first provider answers GET /models with this key, returns the count;
 * - validate — validates the settings without saving them.
 * Users who must keep keys in the browser (browser mode, non-admin) may only call test and validate.
 */
final class ProvidersController
{
    #[Route('/api/providers/{action}', requirements: ['action'=>'get|save|test|validate'], methods:['POST'])]
    public function settings(string $action, Request $request, ProviderVault $vault): JsonResponse
    {
        $id = (int)$request->attributes->get('tg_id');
        $browser = KeyRing::requiresBrowser($id);
        if ($browser && !in_array($action, ['test','validate'], true)) return new JsonResponse(['success'=>false],403);
        try {
            $old = $browser ? [] : $vault->read($id);
            $config = $action === 'get' ? $old : KeyRing::normalize($request->toArray()['config'] ?? [], $old);
            if ($action === 'save') $vault->save($id,$config);
            if ($action === 'test') {
                $provider = $config['providers'][0] ?? throw new \InvalidArgumentException('Выберите провайдера');
                $ch = curl_init($provider['base'].'/models');
                curl_setopt_array($ch,[CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$provider['key']],CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10]);
                $body = json_decode((string)curl_exec($ch),true);
                if (curl_getinfo($ch,CURLINFO_HTTP_CODE)!==200 || !is_array($body['data'] ?? null)) throw new \InvalidArgumentException('Каталог недоступен. Проверьте ключ или укажите модели вручную.');
                $config = ['count'=>count($body['data'])];
            } else {
                foreach ($config['providers'] ?? [] as $i=>$row) $config['providers'][$i]['key']='';
                foreach (['stt','tts'] as $k) if (isset($config[$k])) $config[$k]['key']='';
                foreach (['exa','parallel'] as $k) if (isset($config[$k])) $config[$k]='';
                $config += ['providers'=>[]];
            }
            return new JsonResponse(['success'=>true,'data'=>$config],200,['Cache-Control'=>'no-store']);
        } catch (\InvalidArgumentException|\TypeError $e) {
            return new JsonResponse(['success'=>false,'error'=>$e instanceof \TypeError ? 'Invalid settings' : $e->getMessage()],422);
        }
    }
}
