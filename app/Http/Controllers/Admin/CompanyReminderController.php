<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AccountStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Company;
use App\Notifications\CompanyReminder;
use App\Support\Notifications\Notify;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Rappeler une entreprise : un message libre aux gérants, dans l'application et par e-mail.
 */
class CompanyReminderController extends Controller
{
    /** Page ouverte depuis la notification. */
    public const LINKS = ['abonnement' => 'company.subscription', 'accueil' => 'dashboard'];

    public function store(Request $request, Company $company): RedirectResponse
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:120'],
            'message' => ['required', 'string', 'max:2000'],
            'link' => ['required', Rule::in(array_keys(self::LINKS))],
        ]);

        $managers = $company->users()->where('role', Role::CompanyAdmin)->where('status', AccountStatus::Active)->get();
        if ($managers->isEmpty()) {
            return back()->withErrors(['subject' => 'Cette entreprise n’a aucun gérant actif à prévenir.']);
        }

        Notify::send($managers, CompanyReminder::make($data['subject'], $data['message'], self::LINKS[$data['link']]));
        AuditLog::record('company.reminder_sent', $company, new: ['subject' => $data['subject']]);

        $by = $managers->filter(fn ($m) => filled($m->email))->isNotEmpty() ? ' (application et e-mail)' : ' (application)';

        return back()->with('success', "Rappel envoyé au gérant de « {$company->name} »{$by}.");
    }
}
