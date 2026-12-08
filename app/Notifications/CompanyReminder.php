<?php

namespace App\Notifications;

/**
 * Rappel écrit par l'équipe Motriks au gérant d'une entreprise : sous la cloche, en push et par e-mail.
 */
class CompanyReminder extends TextNotification
{
    protected bool $mail = true;

    public static function make(string $subject, string $message, string $routeName): self
    {
        return new self('company_reminder', 'reminder', $subject, $message, $routeName);
    }

    protected function actionLabel(): string
    {
        return $this->routeName === 'company.subscription' ? 'Ouvrir mon abonnement' : parent::actionLabel();
    }
}
