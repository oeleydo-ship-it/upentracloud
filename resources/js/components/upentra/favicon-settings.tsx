import { router, useForm } from "@inertiajs/react";
import { ImageUp, RotateCcw } from "lucide-react";
import { type FormEvent, useEffect, useRef, useState } from "react";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";

const DEFAULT_ICON = "/favicon.svg";

/**
 * Points this tab's <link rel="icon"> tags at the current favicon, so a save shows up
 * without a reload. Other tabs pick it up on their next full page load.
 */
function applyFavicon(url: string | null) {
    document.head
        .querySelectorAll("link[data-favicon]")
        .forEach((el) => el.remove());

    const links: [string, string, string?][] = url
        ? [
              ["icon", url],
              ["apple-touch-icon", url],
          ]
        : [
              ["icon", "/favicon.ico"],
              ["icon", "/favicon.svg", "image/svg+xml"],
              ["apple-touch-icon", "/apple-touch-icon.png"],
          ];

    for (const [rel, href, type] of links) {
        const link = document.createElement("link");
        link.rel = rel;
        link.href = href;
        if (type) link.type = type;
        link.setAttribute("data-favicon", "");
        document.head.appendChild(link);
    }
}

export function FaviconSettingsPanel({
    faviconUrl,
}: {
    faviconUrl: string | null;
}) {
    const input = useRef<HTMLInputElement>(null);
    const [preview, setPreview] = useState<string | null>(null);
    const [resetting, setResetting] = useState(false);
    const form = useForm<{ favicon: File | null }>({ favicon: null });

    const firstRender = useRef(true);
    useEffect(() => {
        if (firstRender.current) {
            firstRender.current = false;
            return;
        }
        applyFavicon(faviconUrl);
    }, [faviconUrl]);

    useEffect(
        () => () => {
            if (preview) URL.revokeObjectURL(preview);
        },
        [preview],
    );

    const choose = (file: File | null) => {
        form.setData("favicon", file);
        form.clearErrors();
        setPreview(file ? URL.createObjectURL(file) : null);
    };

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.post("/admin/settings/favicon", {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setPreview(null);
                if (input.current) input.current.value = "";
            },
        });
    };

    const reset = () => {
        router.delete("/admin/settings/favicon", {
            preserveScroll: true,
            onStart: () => setResetting(true),
            onFinish: () => setResetting(false),
        });
    };

    const shown = preview ?? faviconUrl ?? DEFAULT_ICON;

    return (
        <form
            onSubmit={save}
            className="flex max-w-2xl flex-col gap-4 rounded-lg border bg-card p-5"
        >
            <div>
                <Label htmlFor="favicon">Favicon</Label>
                <p className="mt-1 text-sm text-muted-foreground">
                    The icon in browser tabs and bookmarks on every page. PNG,
                    SVG or ICO up to 512 KB; a square image of at least 64×64
                    looks best.
                </p>
            </div>

            <div className="flex items-center gap-4">
                <div className="flex items-center gap-2 rounded-md border bg-muted/40 px-3 py-2">
                    <img
                        src={shown}
                        alt="Current favicon"
                        className="size-8 rounded-sm object-contain"
                    />
                    <img
                        src={shown}
                        alt=""
                        aria-hidden="true"
                        className="size-4 object-contain"
                    />
                </div>
                <div className="text-sm">
                    <p className="font-medium">
                        {preview
                            ? "New icon, not saved yet"
                            : faviconUrl
                              ? "Custom icon"
                              : "Upentra default"}
                    </p>
                    {preview && form.data.favicon ? (
                        <p className="text-muted-foreground">
                            {form.data.favicon.name}
                        </p>
                    ) : null}
                </div>
            </div>

            <input
                ref={input}
                id="favicon"
                name="favicon"
                type="file"
                accept=".png,.svg,.ico,image/png,image/svg+xml,image/x-icon,image/vnd.microsoft.icon"
                onChange={(e) => choose(e.target.files?.[0] ?? null)}
                className="block w-full text-sm text-muted-foreground file:mr-3 file:rounded-md file:border-0 file:bg-secondary file:px-3 file:py-1.5 file:text-sm file:font-medium file:text-secondary-foreground hover:file:bg-secondary/80"
            />

            {form.errors.favicon ? (
                <p className="text-sm text-destructive">
                    {form.errors.favicon}
                </p>
            ) : null}

            <div className="flex flex-wrap gap-2">
                <Button disabled={!form.data.favicon || form.processing}>
                    <ImageUp />
                    Upload favicon
                </Button>
                {faviconUrl ? (
                    <Button
                        type="button"
                        variant="outline"
                        onClick={reset}
                        disabled={resetting}
                    >
                        <RotateCcw />
                        Use the default
                    </Button>
                ) : null}
            </div>
        </form>
    );
}
