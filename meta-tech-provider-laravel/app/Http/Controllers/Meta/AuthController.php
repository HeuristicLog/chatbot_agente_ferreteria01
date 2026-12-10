<?php

namespace App\Http\Controllers\Meta;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\CompanyMetaConfig;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:6'],
        ], [
            'email.required' => 'Ingresa tu correo electrónico.',
            'email.email' => 'El formato del correo electrónico no es válido.',
            'password.required' => 'Ingresa tu contraseña.',
            'password.min' => 'La contraseña debe tener al menos 6 caracteres.',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                'VALIDATION_ERROR',
                'validation',
                'Revisa los campos obligatorios del inicio de sesión.',
                422,
                'Corrige el correo o la contraseña e intenta nuevamente.',
                null,
                null,
                $validator->errors()
            );
        }

        $email = Str::lower(trim($request->input('email')));
        $throttleKey = 'login:' . sha1($email . '|' . $request->ip());

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            return ApiResponse::error(
                'AUTH_LOCKED_OUT',
                'auth',
                "Demasiados intentos fallidos. Tu cuenta está bloqueada temporalmente por {$seconds} segundos.",
                429,
                'Espera a que finalice el bloqueo antes de volver a intentar.'
            );
        }

        $user = User::with('company.metaConfig')->where('email', $email)->first();

        if (!$user || !Hash::check($request->input('password'), $user->password)) {
            RateLimiter::hit($throttleKey, 60);
            $remaining = max(0, 5 - RateLimiter::attempts($throttleKey));

            return ApiResponse::error(
                'AUTH_INVALID_CREDENTIALS',
                'auth',
                'Usuario o contraseña incorrectos. Verifica tus credenciales.',
                401,
                $remaining > 0
                    ? "Te quedan {$remaining} intentos antes del bloqueo temporal de seguridad."
                    : 'Se alcanzó el límite de intentos; espera 60 segundos.'
            );
        }

        RateLimiter::clear($throttleKey);

        $token = $user->createToken('meta-tech-provider-ui')->plainTextToken;

        return ApiResponse::ok([
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'company' => $user->company,
            ],
        ], 'Inicio de sesión exitoso.');
    }

    public function register(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'company_name' => ['required', 'string', 'min:2', 'max:160'],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'domain' => ['nullable', 'string', 'max:255'],
        ], [
            'email.unique' => 'Ya existe una cuenta registrada con ese correo electrónico.',
            'password.min' => 'La contraseña debe tener al menos 8 caracteres.',
        ]);

        if ($validator->fails()) {
            return ApiResponse::error(
                'VALIDATION_ERROR',
                'validation',
                'No se pudo registrar la empresa. Revisa los campos.',
                422,
                null,
                null,
                null,
                $validator->errors()
            );
        }

        $company = Company::create([
            'name' => $request->input('company_name'),
            'domain' => $request->input('domain'),
            'ssl_status' => 'pending',
            'active' => true,
        ]);

        CompanyMetaConfig::create([
            'company_id' => $company->id,
            'graph_version' => 'v21.0',
            'default_connection_type' => 'cloud_api',
            'http_timeout_seconds' => 15,
        ]);

        $user = User::create([
            'company_id' => $company->id,
            'name' => $request->input('name'),
            'email' => Str::lower(trim($request->input('email'))),
            'role' => 'admin',
            'password' => Hash::make($request->input('password')),
        ]);

        $token = $user->createToken('meta-tech-provider-ui')->plainTextToken;

        return ApiResponse::ok([
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'company' => $company->load('metaConfig'),
            ],
        ], 'Empresa y cuenta administradora creadas correctamente.', 201);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load('company.metaConfig');

        return ApiResponse::ok([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'company' => $user->company,
        ], 'Sesión activa.');
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()?->delete();

        return ApiResponse::ok(null, 'Sesión cerrada correctamente.');
    }
}
