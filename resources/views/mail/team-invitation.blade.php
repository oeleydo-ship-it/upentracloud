<x-mail::message>
# Join {{ $teamName }} on Upentra

You've been invited to join **{{ $teamName }}** as {{ strtolower($role) }}. Once you accept, you'll see the team's servers and apps in your dashboard.

<x-mail::button :url="$acceptUrl">
Accept invitation
</x-mail::button>

This invitation expires on {{ $expiresAt }}. If you don't have an Upentra account yet, create one with this email address first.

If you weren't expecting this, you can ignore this email.
</x-mail::message>
