{{-- Runs a command with the app's environment variables added: node -e "$app_env_js" -- <.env.json> <command>... (see ScriptRenderer::appEnvLoader). --}}
app_env_js=@sh(app(\App\Domains\Provisioning\ScriptRenderer::class)->appEnvLoader())
