@if (($gitToken ?? null) !== null)
{{-- A private https repository: git asks this helper for the access token, which it reads
     from the environment, so the token is never on a command line, in the remote URL or in
     .git/config, and nothing here prints it. --}}
export UPENTRA_GIT_USER=@sh($gitUser)
export UPENTRA_GIT_TOKEN=@sh($gitToken)
git() {
    command git -c credential.helper= \
        -c 'credential.helper=!f() { test "$1" = get || return 0; printf "username=%s\npassword=%s\n" "$UPENTRA_GIT_USER" "$UPENTRA_GIT_TOKEN"; }; f' \
        "$@"
}
@endif
