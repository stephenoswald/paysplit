<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginUserRequest;
use App\Http\Requests\Auth\RegisterUserRequest;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(RegisterUserRequest $request): JsonResponse
    {
        $data = $request->validated();
        $user = User::create([
            'first_name' => $data['first_name'], 'last_name' => $data['last_name'],
            'name' => trim($data['first_name'].' '.$data['last_name']),
            'email' => $data['email'], 'password' => $data['password'],
        ]);
        event(new Registered($user));

        return response()->json([
            'data' => ['user' => $this->userData($user), ...$this->issueToken($user)],
            'message' => 'Account created. Verify your email before accessing protected features.',
        ], 201);
    }

    public function login(LoginUserRequest $request): JsonResponse
    {
        $data = $request->validated();
        $user = User::where('email', $data['email'])->first();

        if ($user === null || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }

        if (! $user->hasVerifiedEmail()) {
            return response()->json([
                'message' => 'Email verification is required before signing in.',
                'code' => 'email_not_verified',
            ], 403);
        }

        return response()->json([
            'data' => ['user' => $this->userData($user), ...$this->issueToken($user)],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => ['user' => $this->userData($request->user())]]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Signed out successfully.']);
    }

    private function issueToken(User $user): array
    {
        $issuedToken = $user->createToken('mobile-api');
        $expirationMinutes = (int) config('sanctum.expiration', 43200);

        return [
            'token' => $issuedToken->plainTextToken,
            'token_type' => 'Bearer',
            'token_expires_at' => $issuedToken->accessToken->created_at
                ->copy()->addMinutes($expirationMinutes)->toISOString(),
        ];
    }

    private function userData(User $user): array
    {
        return [
            'id' => (string) $user->getKey(), 'first_name' => $user->first_name,
            'last_name' => $user->last_name, 'name' => $user->name, 'email' => $user->email,
            'email_verified' => $user->hasVerifiedEmail(), 'country_code' => $user->country_code,
            'phone_number' => $user->phone_number,
        ];
    }
}
