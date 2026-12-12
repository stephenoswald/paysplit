<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateProfileRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => [
            'first_name' => $user->first_name, 'last_name' => $user->last_name,
            'email' => $user->email, 'email_verified' => $user->hasVerifiedEmail(),
            'country_code' => $user->country_code, 'phone_number' => $user->phone_number,
            'expected_salary_day' => $user->expected_salary_day,
        ]]);
    }

    public function update(UpdateProfileRequest $request): JsonResponse
    {
        $request->user()->update($request->validated());

        return $this->show($request);
    }
}
