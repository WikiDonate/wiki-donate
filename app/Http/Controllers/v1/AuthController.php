<?php

namespace App\Http\Controllers\v1;

use App\Http\Controllers\Controller;
use App\Http\Resources\v1\UserResource;
use App\Mail\TemporaryPasswordMail;
use App\Models\User;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'username' => 'required_without:email',
                'email' => 'required_without:username|email',
                'password' => 'required',
            ]);

            if ($validator->fails()) {
                return response()->json(
                    [
                        'success' => false,
                        'message' => 'Error',
                        'errors' => $validator->errors()->all(),
                    ],
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            $field = $request->filled('email') ? 'email' : 'username';
            $credentials = [
                $field => $request->$field,
                'password' => $request->password,
            ];

            if (! Auth::attempt($credentials)) {
                return response()->json(
                    [
                        'success' => false,
                        'message' => 'Error',
                        'errors' => ['Incorrect username/password.'],
                    ],
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            $user = Auth::user();

            if (! $user->hasVerifiedEmail()) {
                Auth::logout();

                return response()->json(
                    [
                        'success' => false,
                        'message' => 'Error',
                        'errors' => ['Please verify your email before logging in.'],
                    ],
                    Response::HTTP_FORBIDDEN,
                );
            }

            $user = Auth::user();
            $token = $user->createToken('authToken')->plainTextToken;

            return response()->json(
                [
                    'success' => true,
                    'message' => 'User logged successfully',
                    'data' => array_merge(
                        (new UserResource($user))->resolve(),
                        ['token' => $token]
                    ),
                ],
                Response::HTTP_OK,
            );
        } catch (Exception $e) {
            Log::error('Login error: '.$e->getMessage());

            return response()->json(
                [
                    'success' => false,
                    'message' => 'Exceptions error',
                    'errors' => ['An unexpected error occurred. Please try again.'],
                ],
                Response::HTTP_EXPECTATION_FAILED,
            );
        }
    }

    public function logout(Request $request)
    {
        try {
            $request->user()->currentAccessToken()->delete();

            return response()->json(
                [
                    'success' => true,
                    'message' => 'User logged out successfully',
                ],
                Response::HTTP_OK,
            );
        } catch (Exception $e) {
            return response()->json(
                [
                    'success' => false,
                    'errors' => [$this->apiErrorMessage($e)],
                ],
                Response::HTTP_EXPECTATION_FAILED,
            );
        }
    }

    public function forgotPassword(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'email' => 'required|email',
            ]);

            if ($validator->fails()) {
                return response()->json(
                    [
                        'success' => false,
                        'message' => 'Error',
                        'errors' => $validator->errors()->all(),
                    ],
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            $user = User::where('email', $request->email)->first();

            if ($user) {
                $temporaryPassword = Str::random(8);
                $user->password = $temporaryPassword;
                $user->save();
                $user->tokens()->delete();

                Mail::to($user->email)->queue(
                    new TemporaryPasswordMail($temporaryPassword),
                );
            }

            return response()->json(
                [
                    'success' => true,
                    'message' => 'A temporary password has been sent to your email.',
                ],
                Response::HTTP_OK,
            );
        } catch (Exception $e) {
            return response()->json(
                [
                    'success' => false,
                    'message' => 'Exceptions error',
                    'errors' => [$this->apiErrorMessage($e)],
                ],
                Response::HTTP_EXPECTATION_FAILED,
            );
        }
    }
}
