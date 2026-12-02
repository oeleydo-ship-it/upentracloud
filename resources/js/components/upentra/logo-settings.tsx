import { router, useForm } from "@inertiajs/react";
import { ImageUp, RotateCcw } from "lucide-react";
import { type FormEvent, useEffect, useRef, useState } from "react";
import AppLogoIcon from "@/components/app-logo-icon";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";

/** Upload or reset the platform logo shown in the sidebar and on the sign-in pages. */
export function LogoSettingsPanel({ logoUrl }: { logoUrl: string | null }) {
    const input = useRef<HTMLInputElement>(null);
    const [preview, setPreview] = useState<string | null>(null);
    const [resetting, setResetting] = useState(false);
    const form = useForm<{ logo: File | null }>({ logo: null });

    useEffect(
        () => () => {
            if (preview) URL.revokeObjectURL(preview);
        },
        [preview],
    );

    const choose = (file: File | null) => {
        form.setData("logo", file);
        form.clearErrors();
        setPreview(file ? URL.createObjectURL(file) : null);
    };

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.post("/admin/settings/logo", {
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
        router.delete("/admin/settings/logo", {
            preserveScroll: true,
            onStart: () => setResetting(true),
            onFinish: () => setResetting(false),
        });
    };

    const shown = preview ?? logoUrl;

    return (
        <form
            onSubmit={save}
            className="flex max-w-2xl flex-col gap-4 rounded-lg border bg-card p-5"
        >
            <div>
                <Label htmlFor="logo">Logo</Label>
                <p className="mt-1 text-sm text-muted-foreground">
                    Shown at the top of the sidebar and on the sign-in and
                    registration pages, next to the app name. PNG, SVG, JPG or
                    WebP up to 1 MB; a square image of at least 128×128 with a
                    transparent background looks best.
                </p>
            </div>

            <div className="flex items-center gap-4">
                {/* Preview on the sidebar's dark background and on a light page. */}
                <div className="flex items-center gap-2 rounded-md bg-sidebar px-3 py-2">
                    {shown ? (
                        <img
                            src={shown}
                            alt="Current logo"
                            className="size-8 rounded-md object-contain"
                        />
                    ) : (
                        <span className="flex size-8 items-center justify-center rounded-md bg-sidebar-accent text-white">
                            <AppLogoIcon className="size-6" />
                        </span>
                    )}
                </div>
                <div className="flex items-center gap-2 rounded-md border bg-background px-3 py-2">
                    {shown ? (
                        <img
                            src={shown}
                            alt=""
                            aria-hidden="true"
                            className="size-8 rounded-md object-contain"
                        />
                    ) : (
                        <span className="flex size-8 items-center justify-center rounded-md bg-sidebar text-white">
                            <AppLogoIcon className="size-6" />
                        </span>
                    )}
                </div>
                <div className="text-sm">
                    <p className="font-medium">
                        {preview
                            ? "New logo, not saved yet"
                            : logoUrl
                              ? "Custom logo"
                              : "Upentra default"}
                    </p>
                    {preview && form.data.logo ? (
                        <p className="text-muted-foreground">
                            {form.data.logo.name}
                        </p>
                    ) : null}
                </div>
            </div>

            <input
                ref={input}
                id="logo"
                name="logo"
                type="file"
                accept=".png,.svg,.jpg,.jpeg,.webp,image/png,image/svg+xml,image/jpeg,image/webp"
                onChange={(e) => choose(e.target.files?.[0] ?? null)}
                className="block w-full text-sm text-muted-foreground file:mr-3 file:rounded-md file:border-0 file:bg-secondary file:px-3 file:py-1.5 file:text-sm file:font-medium file:text-secondary-foreground hover:file:bg-secondary/80"
            />

            {form.errors.logo ? (
                <p className="text-sm text-destructive">{form.errors.logo}</p>
            ) : null}

            <div className="flex flex-wrap gap-2">
                <Button disabled={!form.data.logo || form.processing}>
                    <ImageUp />
                    Upload logo
                </Button>
                {logoUrl ? (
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
