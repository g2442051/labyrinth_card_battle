<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Models\UserRepository;
use App\Support\Csrf;
use App\Support\Session;
use App\Support\View;
use Throwable;

/**
 * ログイン・自動新規登録・ログアウトを制御するコントローラ。
 */
final class AuthController
{
    public function login(): void
    {
        if (Session::userId() !== null) {
            header('Location: /mypage');
            exit;
        }

        $error = '';
        $usernameValue = '';

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            Csrf::requireValid();

            $username = trim((string)($_POST['username'] ?? ''));
            $password = (string)($_POST['password'] ?? '');
            $usernameValue = $username;

            $nameLen = function_exists('mb_strlen') ? mb_strlen($username, 'UTF-8') : strlen($username);

            if ($username === '' || $password === '') {
                $error = 'ユーザー名とパスワードを入力してください。';
            } elseif ($nameLen > 50) {
                $error = 'ユーザー名は50文字以内で入力してください。';
            } else {
                $userRepo = new UserRepository();
                $user = $userRepo->findByUsername($username);

                if ($user !== null) {
                    if (password_verify($password, (string)$user['password_hash'])) {
                        Session::login((int)$user['id']);
                        header('Location: /mypage');
                        exit;
                    }
                    $error = 'パスワードが間違っています。';
                } else {
                    // 未登録ユーザー名なら新規登録してそのままログインする（現行仕様維持）
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    try {
                        $newUserId = $userRepo->create($username, $hash);
                        Session::login($newUserId);
                        header('Location: /mypage');
                        exit;
                    } catch (Throwable $e) {
                        error_log('[Register Error] ' . $e->getMessage());
                        $error = '登録に失敗しました。別のユーザー名でお試しください。';
                    }
                }
            }
        }

        View::render('auth/login', [
            'title'         => 'ログイン - 迷宮のトランプバトル',
            'bodyClass'     => 'page-login',
            'includeJs'     => false,
            'error'         => $error,
            'usernameValue' => $usernameValue,
        ]);
    }

    public function logout(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            header('Location: ' . (Session::userId() !== null ? '/mypage' : '/login'));
            exit;
        }

        Csrf::requireValid();
        Session::destroy();

        header('Location: /login');
        exit;
    }
}
