import { Link, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    Bot,
    Check,
    CheckCircle2,
    Copy,
    Loader2,
    Send,
    Sparkles,
    Terminal,
    Wrench,
} from 'lucide-react';
import { type FormEvent, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useClipboard } from '@/hooks/use-clipboard';
import { postJson } from '@/lib/json-request';

type AnalysisResult = {
    summary: string;
    detectedError: string | null;
    category: string;
    rootCause: string;
    steps: string[];
    commands: string[];
    deployGuide: string[];
};

type ChatMessage = {
    role: 'user' | 'assistant';
    content: string;
};

const QUICK_PROMPTS = [
    'How do I deploy this app step by step?',
    'What environment variables does this stack need?',
    'Why is my site returning 502 or timing out?',
    'How do I configure SSL and custom domains?',
];

export function AiDeploymentAssistant({
    appUlid,
    appName,
    deploymentUlid,
    hasFailedDeployment,
    available,
}: {
    appUlid: string;
    appName: string;
    deploymentUlid?: string | null;
    hasFailedDeployment: boolean;
    available: boolean;
}) {
    const { isSuperAdmin } = usePage().props;
    const [analyzing, setAnalyzing] = useState(false);
    const [analysis, setAnalysis] = useState<AnalysisResult | null>(null);
    const [analysisModel, setAnalysisModel] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);

    const [messages, setMessages] = useState<ChatMessage[]>([]);
    const [question, setQuestion] = useState('');
    const [asking, setAsking] = useState(false);
    const [copied, copy] = useClipboard();

    const runAnalysis = async () => {
        if (analyzing) return;
        setAnalyzing(true);
        setError(null);
        try {
            const { ok, data } = await postJson<{
                analysis?: AnalysisResult;
                model?: string;
                message?: string;
            }>(`/apps/${appUlid}/ai/analyze`, {
                deployment: deploymentUlid ?? null,
            });
            if (!ok || !data.analysis) {
                setError(
                    data.message ??
                        'Could not run AI analysis. Please check AI settings.',
                );
                return;
            }
            setAnalysis(data.analysis);
            setAnalysisModel(data.model ?? null);
        } catch (err) {
            setError(
                err instanceof Error
                    ? err.message
                    : 'Could not run AI analysis. Please check AI settings.',
            );
        } finally {
            setAnalyzing(false);
        }
    };

    const sendQuestion = async (promptText: string) => {
        const trimmed = promptText.trim();
        if (!trimmed || asking) return;
        setAsking(true);
        setError(null);
        const nextHistory: ChatMessage[] = [
            ...messages,
            { role: 'user', content: trimmed },
        ];
        setMessages(nextHistory);
        setQuestion('');

        try {
            const { ok, data } = await postJson<{
                reply?: string;
                model?: string;
                message?: string;
            }>(`/apps/${appUlid}/ai/chat`, {
                question: trimmed,
                deployment: deploymentUlid ?? null,
                history: messages.slice(-8),
            });
            if (!ok || !data.reply) {
                setError(
                    data.message ??
                        'Could not get a response from the AI assistant.',
                );
                return;
            }
            setMessages([
                ...nextHistory,
                { role: 'assistant', content: data.reply },
            ]);
            if (data.model) {
                setAnalysisModel(data.model);
            }
        } catch (err) {
            setError(
                err instanceof Error
                    ? err.message
                    : 'Could not get a response from the AI assistant.',
            );
        } finally {
            setAsking(false);
        }
    };

    const handleSubmit = (event: FormEvent) => {
        event.preventDefault();
        void sendQuestion(question);
    };

    return (
        <section
            id="ai-deployment-assistant"
            className="rounded-xl border bg-card p-6 shadow-2xs"
        >
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="flex items-start gap-3">
                    <div className="flex size-9 shrink-0 items-center justify-center rounded-lg border bg-primary/10 text-primary">
                        <Sparkles className="size-4" />
                    </div>
                    <div>
                        <h2 className="flex items-center gap-2 text-base font-semibold">
                            AI Deployment Assistant
                            {analysisModel ? (
                                <span className="rounded bg-muted px-1.5 py-0.5 font-mono text-[10px] font-normal text-muted-foreground">
                                    {analysisModel}
                                </span>
                            ) : null}
                        </h2>
                        <p className="mt-0.5 text-xs text-muted-foreground">
                            Detects errors in {appName}’s deployment logs and
                            guides you step by step on how to fix and deploy.
                        </p>
                    </div>
                </div>

                {available ? (
                    <Button
                        type="button"
                        size="sm"
                        variant={hasFailedDeployment ? 'default' : 'outline'}
                        onClick={() => void runAnalysis()}
                        disabled={analyzing}
                        className="gap-1.5"
                    >
                        {analyzing ? (
                            <Loader2 className="size-3.5 animate-spin" />
                        ) : (
                            <Wrench className="size-3.5" />
                        )}
                        {analyzing
                            ? 'Analyzing logs…'
                            : hasFailedDeployment
                              ? 'Detect Error & Fix'
                              : 'Analyze & Deployment Guide'}
                    </Button>
                ) : null}
            </div>

            {!available ? (
                <div className="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-dashed bg-muted/20 p-4 text-xs text-muted-foreground">
                    <span>
                        {isSuperAdmin
                            ? 'AI Deployment Assistant is not configured yet. Enable it and add an OpenAI, Anthropic, or Gemini API key in Platform Settings.'
                            : 'AI Deployment Assistant is currently unavailable for this workspace.'}
                    </span>
                    {isSuperAdmin ? (
                        <Button size="sm" variant="outline" asChild>
                            <Link href="/admin/settings?tab=ai">
                                Configure AI Settings
                            </Link>
                        </Button>
                    ) : null}
                </div>
            ) : (
                <>
                    {error ? (
                        <div className="mt-4 rounded-lg border border-destructive/30 bg-destructive/5 px-3.5 py-2.5 text-xs text-destructive">
                            {error}
                        </div>
                    ) : null}

                    {analysis ? (
                        <div className="mt-4 space-y-4 rounded-lg border bg-muted/15 p-4 text-sm">
                            <div className="flex flex-wrap items-start justify-between gap-2">
                                <div className="flex items-start gap-2">
                                    {analysis.detectedError ? (
                                        <AlertTriangle className="mt-0.5 size-4 shrink-0 text-amber-500" />
                                    ) : (
                                        <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-emerald-500" />
                                    )}
                                    <div>
                                        <p className="font-medium text-foreground">
                                            {analysis.summary}
                                        </p>
                                        {analysis.detectedError ? (
                                            <p className="mt-1 rounded bg-destructive/10 px-2 py-1 font-mono text-xs text-destructive">
                                                Detected error:{' '}
                                                {analysis.detectedError}
                                            </p>
                                        ) : null}
                                    </div>
                                </div>
                                <span className="rounded-full bg-muted px-2.5 py-0.5 font-mono text-[11px] uppercase text-muted-foreground">
                                    {analysis.category}
                                </span>
                            </div>

                            {analysis.rootCause ? (
                                <div>
                                    <h3 className="text-xs font-semibold tracking-wide uppercase text-muted-foreground">
                                        Root cause
                                    </h3>
                                    <p className="mt-1 text-xs leading-relaxed text-foreground/90 whitespace-pre-wrap">
                                        {analysis.rootCause}
                                    </p>
                                </div>
                            ) : null}

                            {analysis.steps.length > 0 ? (
                                <div>
                                    <h3 className="text-xs font-semibold tracking-wide uppercase text-muted-foreground">
                                        Recommended fix steps
                                    </h3>
                                    <ol className="mt-1.5 list-decimal space-y-1 pl-4 text-xs text-foreground/90">
                                        {analysis.steps.map((step, idx) => (
                                            <li key={idx}>{step}</li>
                                        ))}
                                    </ol>
                                </div>
                            ) : null}

                            {analysis.commands.length > 0 ? (
                                <div>
                                    <h3 className="flex items-center gap-1.5 text-xs font-semibold tracking-wide uppercase text-muted-foreground">
                                        <Terminal className="size-3.5" />
                                        Suggested commands
                                    </h3>
                                    <div className="mt-1.5 space-y-1.5">
                                        {analysis.commands.map((cmd, idx) => (
                                            <div
                                                key={idx}
                                                className="flex items-center justify-between gap-2 rounded border bg-background px-2.5 py-1.5 font-mono text-xs"
                                            >
                                                <code className="truncate">
                                                    {cmd}
                                                </code>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        void copy(cmd)
                                                    }
                                                    className="shrink-0 text-muted-foreground hover:text-foreground"
                                                    aria-label="Copy command"
                                                >
                                                    {copied === cmd ? (
                                                        <Check className="size-3.5 text-emerald-500" />
                                                    ) : (
                                                        <Copy className="size-3.5" />
                                                    )}
                                                </button>
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            ) : null}

                            {analysis.deployGuide.length > 0 ? (
                                <div>
                                    <h3 className="text-xs font-semibold tracking-wide uppercase text-muted-foreground">
                                        How to deploy this app
                                    </h3>
                                    <ol className="mt-1.5 list-decimal space-y-1 pl-4 text-xs text-foreground/90">
                                        {analysis.deployGuide.map(
                                            (step, idx) => (
                                                <li key={idx}>{step}</li>
                                            ),
                                        )}
                                    </ol>
                                </div>
                            ) : null}
                        </div>
                    ) : null}

                    {/* Quick prompts */}
                    <div className="mt-4 flex flex-wrap gap-1.5">
                        {QUICK_PROMPTS.map((prompt) => (
                            <button
                                key={prompt}
                                type="button"
                                disabled={asking}
                                onClick={() => void sendQuestion(prompt)}
                                className="rounded-full border bg-muted/30 px-2.5 py-1 text-[11px] text-muted-foreground transition-colors hover:border-primary/40 hover:bg-muted hover:text-foreground disabled:opacity-50"
                            >
                                {prompt}
                            </button>
                        ))}
                    </div>

                    {/* Conversation history */}
                    {messages.length > 0 ? (
                        <div className="mt-4 max-h-80 space-y-2.5 overflow-y-auto rounded-lg border bg-muted/10 p-3">
                            {messages.map((m, idx) => (
                                <div
                                    key={idx}
                                    className={
                                        m.role === 'user'
                                            ? 'ml-8 rounded-lg bg-primary/10 px-3 py-2 text-xs text-foreground'
                                            : 'mr-4 flex gap-2 rounded-lg border bg-card px-3 py-2 text-xs text-foreground'
                                    }
                                >
                                    {m.role === 'assistant' ? (
                                        <Bot className="mt-0.5 size-3.5 shrink-0 text-primary" />
                                    ) : null}
                                    <div className="leading-relaxed whitespace-pre-wrap">
                                        {m.content}
                                    </div>
                                </div>
                            ))}
                            {asking ? (
                                <div className="mr-4 flex items-center gap-2 rounded-lg border bg-card px-3 py-2 text-xs text-muted-foreground">
                                    <Loader2 className="size-3.5 animate-spin text-primary" />
                                    Thinking…
                                </div>
                            ) : null}
                        </div>
                    ) : null}

                    {/* Ask input */}
                    <form
                        onSubmit={handleSubmit}
                        className="mt-3 flex items-center gap-2"
                    >
                        <Input
                            value={question}
                            onChange={(e) => setQuestion(e.target.value)}
                            placeholder="Ask how to deploy, fix a build error, or configure this app…"
                            disabled={asking}
                            className="h-9 text-xs"
                        />
                        <Button
                            type="submit"
                            size="sm"
                            disabled={asking || question.trim() === ''}
                            className="h-9 gap-1.5 px-3"
                        >
                            {asking ? (
                                <Loader2 className="size-3.5 animate-spin" />
                            ) : (
                                <Send className="size-3.5" />
                            )}
                            Ask
                        </Button>
                    </form>
                </>
            )}
        </section>
    );
}
