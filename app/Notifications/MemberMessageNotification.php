<?php

namespace App\Notifications;

use App\Enums\SignInDestination;
use App\Models\User;
use App\Support\Bowl;
use App\Support\Brand;
use App\Support\MemberMessages;
use App\Support\SignInLink;
use App\Support\Voice;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * What the two one-off member messages share (bowl-pickem.md, slice 7):
 * SeasonWrap, the thank-you, and BowlInvite, the opening.
 *
 * NOT `ShouldQueue`, and that is deliberate: it is sent from inside
 * App\Jobs\SendMemberMessage, which is already a queued job carrying the
 * batch and the daily mail budget. Queued again, the mail would leave from a
 * second job OUTSIDE ThrottleMail and the budget would count intent, not
 * sends (PickReminderNotification, for the same reason).
 *
 * THE SIGN-IN LINK IS IN THE MAIL AND NOWHERE ELSE. A mailed link opens a
 * browser where the member is usually signed out, so every button there is
 * a SignInLink — minted in toMail(), when the mail is actually built, so its
 * seven days start at the send and a job the budget held until tomorrow
 * still mails a fresh one. The inbox row and the push carry a plain URL:
 * both are read inside the app, by somebody already signed in, and a signed
 * link stored in a notifications row would be a credential sitting in a
 * table.
 *
 * Every button that signs somebody in is followed by a line saying it is
 * theirs alone. An ADMIN's buttons sign nobody in — the link is refused for
 * admins (SignInLinkController), who use the panel — so an admin gets the
 * plain URL and no such line.
 *
 * `for:` is explicit on every Voice line: inside the job there is no
 * authenticated user to fall back on, and the failure is silent.
 */
abstract class MemberMessageNotification extends Notification
{
    /**
     * @param  bool  $mail  whether the send was planned WITH a mail, and so
     *                      passed the daily budget. A cap, never a promise:
     *                      via() still drops the mail for an address that
     *                      has unsubscribed since.
     */
    public function __construct(public readonly bool $mail) {}

    /**
     * Mail first: SendMemberMessage sends that channel on its own, ahead of
     * the rest, and gives the reader's claim back if it throws.
     *
     * @return list<string|class-string>
     */
    public function via(object $notifiable): array
    {
        $channels = [];

        if ($this->mail && MemberMessages::mails($notifiable)) {
            $channels[] = 'mail';
        }

        $channels[] = 'database';

        // The subscription IS the consent — a push_subscriptions row can
        // only exist through a grant on a device.
        if ($notifiable->pushSubscriptions()->exists()) {
            $channels[] = WebPushChannel::class;
        }

        return $channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $unsubscribe = URL::signedRoute('newsletter.unsubscribe', [
            'user' => $notifiable->getKey(),
            'list' => 'pickem',
        ]);

        return (new MailMessage)
            ->subject($this->subject($notifiable).' — '.Brand::name())
            ->markdown('mail.member-message', [
                'greeting' => 'Hey, '.$notifiable->first_name.'.',
                'blocks' => $this->blocks($notifiable),
                'unsubscribeUrl' => $unsubscribe,
            ])
            // RFC 8058, as on the pick reminder: the client's own one-click
            // control, naming the pick'em list rather than the digest.
            ->withSymfonyMessage(function ($message) use ($unsubscribe): void {
                $message->getHeaders()->addTextHeader('List-Unsubscribe', "<{$unsubscribe}>");
                $message->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
                $message->getHeaders()->addTextHeader('List-Id', Brand::name().' pick\'em <pickem.'.parse_url(config('app.url'), PHP_URL_HOST).'>');
            });
    }

    public function toWebPush(object $notifiable): WebPushMessage
    {
        return (new WebPushMessage)
            ->title($this->subject($notifiable))
            ->body(Voice::line($this->inboxKey(), $this->replacements(), for: $notifiable))
            ->icon(Brand::asset('icon-192'))
            ->badge(Brand::asset('icon-192'))
            ->tag($this->kind())
            // A push always opens somewhere. With nowhere of its own, that
            // is the inbox, where this same message is waiting.
            ->data(['url' => $this->landing($notifiable) ?? route('notifications')]);
    }

    /**
     * The inbox row. STRUCTURED, never rendered, so the line resolves in the
     * reader's register at read time. A null url is a row that only marks
     * itself read.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => $this->kind(),
            'key' => $this->inboxKey(),
            'replace' => $this->replacements(),
            'url' => $this->landing($notifiable),
        ];
    }

    /** The message's name: its inbox kind, its push tag, its ledger name. */
    abstract protected function kind(): string;

    /** The Voice family its lines live under, without the trailing dot. */
    abstract protected function family(): string;

    /**
     * The mail's body, top to bottom.
     *
     * @return list<array{type: 'line'|'heading'|'prize'|'button'|'link', text?: string, label?: string, prize?: string, url?: string}>
     */
    abstract protected function blocks(User $notifiable): array;

    /** Where the inbox row and the push open: a plain URL, or null for nowhere. */
    abstract protected function landing(User $notifiable): ?string;

    /**
     * What fills the subject, the push and the inbox row. Only a message that
     * names somebody has any.
     *
     * @return array<string, string>
     */
    protected function replacements(): array
    {
        return [];
    }

    protected function subject(object $notifiable): string
    {
        return Voice::line($this->family().'.subject', $this->replacements(), for: $notifiable);
    }

    protected function inboxKey(): string
    {
        return $this->family().'.inbox';
    }

    /**
     * One paragraph, or nothing at all when the line resolves empty — which
     * is what makes a line DELETABLE: take its key out of Voice and the mail
     * simply closes up around it.
     *
     * @param  array<string, string>  $replace
     * @return list<array{type: 'line', text: string}>
     */
    protected function line(string $key, User $notifiable, array $replace = []): array
    {
        $text = Voice::line($key, $replace, for: $notifiable);

        return $text === '' ? [] : [['type' => 'line', 'text' => $text]];
    }

    /**
     * A short bold title over the line that follows it, deletable the same way.
     *
     * @return list<array{type: 'heading', text: string}>
     */
    protected function heading(string $text): array
    {
        return $text === '' ? [] : [['type' => 'heading', 'text' => $text]];
    }

    /**
     * The bowl prize on its gold card: the contest that pays it, what it
     * pays, and one SHORT line under it that names the prize in words, for a
     * reader whose mail blocks the picture. Anything longer goes in the mail.
     * `named: false` where a heading right above has already said the name.
     *
     * @return list<array{type: 'prize', label: ?string, prize: string, text: string}>
     */
    protected function prize(string $key, User $notifiable, bool $named = true): array
    {
        return [[
            'type' => 'prize',
            'label' => $named ? Bowl::CHALLENGE : null,
            'prize' => Bowl::PRIZE,
            'text' => Voice::line($key, Bowl::challenge(), $notifiable),
        ]];
    }

    /**
     * A button, and under it the line saying whose it is.
     *
     * For everybody but an admin it is a sign-in link to one of the fixed
     * destinations, single-use and good for SignInLink::MAILED_DAYS. `$plain`
     * is the same place as an ordinary URL — what an admin gets instead.
     *
     * @return list<array{type: 'line'|'button', text?: string, label?: string, url?: string}>
     */
    protected function button(User $notifiable, string $label, SignInDestination $to, ?string $code, string $plain): array
    {
        if ($notifiable->isAdmin()) {
            return [['type' => 'button', 'label' => $label, 'url' => $plain]];
        }

        return [
            ['type' => 'button', 'label' => $label, 'url' => SignInLink::mailed($notifiable, $to, $code)],
            ...$this->line('notify.member.yours_alone', $notifiable, ['name' => $notifiable->first_name]),
        ];
    }

    /**
     * A plain link that is safe to forward, with the line that says so.
     *
     * @return list<array{type: 'link', text: string, url: string}>
     */
    protected function shareLink(string $key, User $notifiable, string $url): array
    {
        return [['type' => 'link', 'text' => Voice::line($key, for: $notifiable), 'url' => $url]];
    }
}
