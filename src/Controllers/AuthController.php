<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Models\UserRepository;
use App\Support\Csrf;
use App\Support\Session;
use App\Support\View;
use PDOException;
use Throwable;

/**
 * ログイン・新規アカウント登録・ログアウトをそれぞれ独立して制御するコントローラ。
 */
final class AuthController
{
    /**
     * 既存ユーザーのログイン画面・認証処理
     */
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

                if ($user !== null && password_verify($password, (string)$user['password_hash'])) {
                    Session::login((int)$user['id']);
                    header('Location: /mypage');
                    exit;
                }

                // 未登録ユーザー名の入力ミスでも勝手に新規作成せず、統一メッセージで再入力を促す
                $error = 'ユーザー名またはパスワードが間違っています。';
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

    /**
     * 新規アカウント登録画面・作成処理
     */
    public function register(): void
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
            $passwordConfirm = (string)($_POST['password_confirm'] ?? '');
            $usernameValue = $username;

            $nameLen = function_exists('mb_strlen') ? mb_strlen($username, 'UTF-8') : strlen($username);
            $passLen = function_exists('mb_strlen') ? mb_strlen($password, 'UTF-8') : strlen($password);

            if ($username === '' || $password === '' || $passwordConfirm === '') {
                $error = 'すべての項目を入力してください。';
            } elseif ($nameLen > 50) {
                $error = 'ユーザー名は50文字以内で入力してください。';
            } elseif ($passLen < 4) {
                $error = 'パスワードは4文字以上で入力してください。';
            } elseif ($password !== $passwordConfirm) {
                $error = '確認用パスワードが一致しません。';
            } else {
                $userRepo = new UserRepository();

                if ($userRepo->findByUsername($username) !== null) {
                    $error = 'そのユーザー名は既に使用されています。別のユーザー名をお試しください。';
                } else {
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    try {
                        $newUserId = $userRepo->create($username, $hash);
                        Session::login($newUserId);
                        header('Location: /mypage');
                        exit;
                    } catch (PDOException $e) {
                        if ($e->getCode() === '23505') {
                            $error = 'そのユーザー名は既に使用されています。別のユーザー名をお試しください。';
                        } else {
                            error_log('[Register PDO Error] ' . $e->getMessage());
                            $error = '登録に失敗しました。時間をおいて再度お試しください。';
                        }
                    } catch (Throwable $e) {
                        error_log('[Register Error] ' . $e->getMessage());
                        $error = '登録に失敗しました。別のユーザー名でお試しください。';
                    }
                }
            }
        }

        View::render('auth/register', [
            'title'         => '新規登録 - 迷宮のトランプバトル',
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
