import { router, useForm } from '@inertiajs/react';
import { Eye, EyeOff, PlugZap, Sparkles, Trash2 } from 'lucide-react';
import { type FormEvent, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export type AiProviderOption = {
    key: string;
    label: string;
    defaultModel: string;
    baseUrl: string;
    models: string[];
};

export type AiSettings = {
    enabled: boolean;
    provider: string;
    model: string;
    base_url: string;
    has_api_key: boolean;
    api_key_preview: string;
    ready: boolean;
    providers: AiProviderOption[];
};

export function AiSettingsPanel({
    settings,
    errors,
}: {
    settings: AiSettings;
    errors: Record<string, string | undefined>;
}) {
    const [showKey, setShowKey] = useState(false);
    const [testing, setTesting] = useState(false);

    const form = useForm({
        enabled: settings.enabled,
        provider: settings.provider,
        model: settings.model,
        base_url: settings.base_url,
        api_key: '',
        clear_api_key: false,
    });

    const activeProvider =
        settings.providers.find((p) => p.key === form.data.provider) ??
        settings.providers[0];

    const onProviderChange = (nextProvider: string) => {
        const meta = settings.providers.find((p) => p.key === nextProvider);
        form.setData((prev) => ({
            ...prev,
            provider: nextProvider,
            model: meta?.defaultModel ?? prev.model,
        }));
    };

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.put('/admin/settings/ai', {
            preserveScroll: true,
            onSuccess: () => {
                form.setData((prev) => ({
                    ...prev,
                    api_key: '',
                    clear_api_key: false,
                }));
            },
        });
    };

    const testConnection = () => {
        setTesting(true);
        router.post(
            '/admin/settings/ai/test',
            {
                provider: form.data.provider,
                model: form.data.model,
                base_url: form.data.base_url,
                api_key: form.data.api_key,
            },
            {
                preserveScroll: true,
                onFinish: () => setTesting(false),
            },
        );
    };

    const clearKey = () => {
        router.put(
            '/admin/settings/ai',
            {
                enabled: form.data.enabled,
                provider: form.data.provider,
                model: form.data.model,
                base_url: form.data.base_url,
                clear_api_key: true,
            },
            { preserveScroll: true },
        );
    };

    return (
        <section
            aria-labelledby="ai-assistant-config"
            className="max-w-2xl rounded-lg border bg-card p-5"
        >
            <div className="flex items-start justify-between gap-3 border-b pb-4">
                <div className="flex items-start gap-3">
                    <div className="flex size-9 shrink-0 items-center justify-center rounded-lg border bg-primary/10 text-primary">
                        <Sparkles className="size-4" />
                    </div>
                    <div>
                        <h2
                            id="ai-assistant-config"
                            className="text-base font-semibold"
                        >
                            AI Deployment Assistant
                        </h2>
                        <p className="mt-0.5 text-xs text-muted-foreground">
                            Configure the AI provider and API key used to
                            diagnose deployment errors and guide users on how to
                            deploy apps. Keys are encrypted at rest and never
                            exposed to teams.
                        </p>
                    </div>
                </div>
                <span
                    className={
                        settings.ready
                            ? 'rounded-full bg-emerald-500/10 px-2.5 py-0.5 text-xs font-medium text-emerald-600'
                            : 'rounded-full bg-amber-500/10 px-2.5 py-0.5 text-xs font-medium text-amber-600'
                    }
                >
                    {settings.ready
                        ? 'Active'
                        : settings.enabled
                          ? 'Needs API key'
                          : 'Disabled'}
                </span>
            </div>

            <form onSubmit={save} className="mt-4 flex flex-col gap-4">
                <label className="flex cursor-pointer items-start gap-3 rounded-lg border bg-muted/20 p-3.5">
                    <input
                        type="checkbox"
                        checked={form.data.enabled}
                        onChange={(e) =>
                            form.setData('enabled', e.target.checked)
                        }
                        className="mt-0.5 size-4 accent-[var(--signal)]"
                    />
                    <span className="grid gap-0.5 text-sm">
                        <span className="font-medium">
                            Enable AI Deployment Assistant
                        </span>
                        <span className="text-xs text-muted-foreground">
                            Allow teams to analyze failed deployments, detect
                            build/runtime errors, and ask how to deploy apps.
                        </span>
                    </span>
                </label>

                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="grid gap-1.5">
                        <Label htmlFor="ai_provider">AI Provider</Label>
                        <select
                            id="ai_provider"
                            value={form.data.provider}
                            onChange={(e) => onProviderChange(e.target.value)}
                            className="flex h-9 w-full rounded-md border border-input bg-background px-3 py-1 text-sm shadow-2xs focus-visible:ring-1 focus-visible:ring-ring focus-visible:outline-none"
                        >
                            {settings.providers.map((p) => (
                                <option key={p.key} value={p.key}>
                                    {p.label}
                                </option>
                            ))}
                        </select>
                        {errors.provider || form.errors.provider ? (
                            <p className="text-xs text-destructive">
                                {errors.provider ?? form.errors.provider}
                            </p>
                        ) : null}
                    </div>

                    <div className="grid gap-1.5">
                        <Label htmlFor="ai_model">Model</Label>
                        <Input
                            id="ai_model"
                            value={form.data.model}
                            onChange={(e) =>
                                form.setData('model', e.target.value)
                            }
                            placeholder={activeProvider?.defaultModel ?? 'gpt-4o-mini'}
                            list="ai-model-suggestions"
                        />
                        {activeProvider && activeProvider.models.length > 0 ? (
                            <datalist id="ai-model-suggestions">
                                {activeProvider.models.map((m) => (
                                    <option key={m} value={m} />
                                ))}
                            </datalist>
                        ) : null}
                        {errors.model || form.errors.model ? (
                            <p className="text-xs text-destructive">
                                {errors.model ?? form.errors.model}
                            </p>
                        ) : null}
                    </div>
                </div>

                <div className="grid gap-1.5">
                    <div className="flex items-center justify-between">
                        <Label htmlFor="ai_api_key">API Key</Label>
                        {settings.has_api_key ? (
                            <div className="flex items-center gap-2 text-[11px] text-muted-foreground">
                                <span>
                                    Saved ({settings.api_key_preview || '••••'})
                                </span>
                                <button
                                    type="button"
                                    onClick={clearKey}
                                    className="inline-flex items-center gap-1 text-destructive hover:underline"
                                >
                                    <Trash2 className="size-3" />
                                    Clear
                                </button>
                            </div>
                        ) : null}
                    </div>
                    <div className="relative">
                        <Input
                            id="ai_api_key"
                            type={showKey ? 'text' : 'password'}
                            value={form.data.api_key}
                            onChange={(e) =>
                                form.setData('api_key', e.target.value)
                            }
                            placeholder={
                                settings.has_api_key
                                    ? 'Leave blank to keep existing key'
                                    : form.data.provider === 'anthropic'
                                      ? 'sk-ant-...'
                                      : form.data.provider === 'gemini'
                                        ? 'AIza...'
                                        : 'sk-...'
                            }
                            className="pr-9"
                        />
                        <button
                            type="button"
                            onClick={() => setShowKey((v) => !v)}
                            className="absolute top-1/2 right-2.5 -translate-y-1/2 text-muted-foreground hover:text-foreground"
                            aria-label="Toggle AI API key visibility"
                        >
                            {showKey ? (
                                <EyeOff className="size-4" />
                            ) : (
                                <Eye className="size-4" />
                            )}
                        </button>
                    </div>
                    {errors.api_key || form.errors.api_key ? (
                        <p className="text-xs text-destructive">
                            {errors.api_key ?? form.errors.api_key}
                        </p>
                    ) : null}
                </div>

                <div className="grid gap-1.5">
                    <Label htmlFor="ai_base_url">
                        Custom Base URL{' '}
                        <span className="font-normal text-muted-foreground">
                            (optional)
                        </span>
                    </Label>
                    <Input
                        id="ai_base_url"
                        type="url"
                        value={form.data.base_url}
                        onChange={(e) =>
                            form.setData('base_url', e.target.value)
                        }
                        placeholder={
                            activeProvider?.baseUrl ??
                            'https://api.openai.com/v1'
                        }
                    />
                    <p className="text-xs text-muted-foreground">
                        Leave blank to use the provider’s default endpoint. Set
                        this for OpenRouter, Groq, Ollama, LiteLLM, or a private
                        gateway.
                    </p>
                    {errors.base_url || form.errors.base_url ? (
                        <p className="text-xs text-destructive">
                            {errors.base_url ?? form.errors.base_url}
                        </p>
                    ) : null}
                </div>

                <div className="flex flex-wrap items-center gap-3 pt-1">
                    <Button type="submit" disabled={form.processing}>
                        {form.processing ? 'Saving…' : 'Save AI settings'}
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={testing || form.processing}
                        onClick={testConnection}
                    >
                        <PlugZap className="mr-1.5 size-4" />
                        {testing ? 'Testing…' : 'Test connection'}
                    </Button>
                </div>
            </form>
        </section>
    );
}
