{{--
    The one tap between an emailed sign-in link and being signed in. It exists
    because mail scanners open every link in a message before the reader does:
    a link that signed in on GET would be spent by the scanner, and the reader
    would tap a dead link. Scanners do not submit forms. See SignInLinkController.
--}}
<x-layouts.auth :title="'Sign in — '.App\Support\Brand::name()">
    <div class="flex flex-col gap-6" data-sign-in-link>
        <x-auth-header title="Sign in" :description="$line" />

        <form method="POST" action="{{ $action }}" class="flex flex-col gap-6">
            @csrf

            {{-- The page is this one button, reached from a phone's mail
                 app: 48px and body-size type, the size the bowl door's own
                 action is drawn at, not a form's 40. --}}
            <flux:button variant="primary" type="submit" class="min-h-12 w-full text-base">
                Sign me in
            </flux:button>
        </form>
    </div>
</x-layouts.auth>
