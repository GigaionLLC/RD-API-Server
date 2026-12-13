<?php

namespace Database\Seeders;

use App\Models\MailTemplate;
use App\Services\MailService;
use Illuminate\Database\Seeder;

/**
 * Seeds the default English email templates for each MailService template type.
 *
 * Templates use {$var} placeholders that MailService substitutes at send time — in the subject
 * as well as the body:
 *   {$app}        this server's name, from APP_NAME
 *   {$username}   the recipient
 *   {$code}       a verification code
 *   {$expired}    minutes until the code or link stops working
 *   {$link}       the one-time link
 *   {$device}     the device an alarm came from
 *   {$message}    the alarm text
 *   {$ip}         the address the request or the device came from
 *   {$inviter}    who sent the invitation
 *
 * The subject carries {$app} on purpose: someone invited by two servers, or holding accounts on
 * several, has to be able to tell the mails apart before opening one.
 *
 * Idempotent: existing templates of a given type are updated in place.
 */
class MailTemplateSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $templates = [
            [
                'type' => MailService::TYPE_LOGIN_VERIFY,
                'name' => 'Login Verification',
                'subject' => '{$app} sign-in code',
                'contents' => $this->wrap(
                    '<p>Hello {$username},</p>'
                    .'<p>Your sign-in code for {$app} is:</p>'
                    .'<p style="font-size:22px;font-weight:bold;letter-spacing:3px;">{$code}</p>'
                    .'<p>The code expires in {$expired} minutes and can be used once. If you did not try to sign in, someone else may have your password — change it, and tell an administrator.</p>'
                ),
            ],
            [
                'type' => MailService::TYPE_INVITATION,
                'name' => 'Invitation',
                'subject' => '{$inviter} invited you to {$app}',
                'contents' => $this->wrap(
                    '<p>Hello {$username},</p>'
                    .'<p>{$inviter} has invited you to join {$app}.</p>'
                    .'<p><a href="{$link}">Accept the invitation</a></p>'
                    .'<p>The link expires in {$expired} minutes and can be used once. If you were not expecting an invitation, you can ignore this message — no account is created until the link is opened.</p>'
                ),
            ],
            [
                'type' => MailService::TYPE_ALARM,
                'name' => 'Alarm Notification',
                'subject' => 'Security alert from {$app}: {$device}',
                'contents' => $this->wrap(
                    '<p>Hello {$username},</p>'
                    .'<p>A security event was reported by device <strong>{$device}</strong>:</p>'
                    .'<p>{$message}</p>'
                    .'<p>The request came from <strong>{$ip}</strong>. If you were not the person at that machine, open the console, check the connection history for this device, and disconnect any session you do not recognise.</p>'
                ),
            ],
            [
                'type' => MailService::TYPE_PASSWORD_RESET,
                'name' => 'Password Reset',
                'subject' => 'Reset your {$app} password',
                'contents' => $this->wrap(
                    '<p>Hello {$username},</p>'
                    .'<p>Someone asked to reset the password for your {$app} account from {$ip}. To choose a new one, open this link:</p>'
                    .'<p><a href="{$link}">Choose a new password</a></p>'
                    .'<p>The link expires in {$expired} minutes and can be used once. After you set a new password, every RustDesk client signed in with this account is signed out and has to sign in again, and any API keys or install tokens issued from it stop working.</p>'
                    .'<p>If you did not ask for this, do not open the link. Nothing has changed yet, and the password you have now still works.</p>'
                ),
            ],
        ];

        foreach ($templates as $template) {
            MailTemplate::updateOrCreate(
                ['type' => $template['type']],
                [
                    'name' => $template['name'],
                    'subject' => $template['subject'],
                    'contents' => $template['contents'],
                ],
            );
        }
    }

    /**
     * Wrap a fragment in a minimal HTML document shell.
     */
    private function wrap(string $body): string
    {
        return '<!DOCTYPE html><html><body style="font-family:Arial,Helvetica,sans-serif;color:#333;">'
            .$body
            .'</body></html>';
    }
}
