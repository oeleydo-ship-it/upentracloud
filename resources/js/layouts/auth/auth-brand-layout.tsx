import { Link } from "@inertiajs/react";
import BrandMark, { useAppName } from "@/components/brand-mark";
import { home } from "@/routes";
import type { AuthLayoutProps } from "@/types";

/** Sign-in, registration and the other auth pages: one centered column on a plain background. */
export default function AuthBrandLayout({
    children,
    title,
    description,
}: AuthLayoutProps) {
    const appName = useAppName();

    return (
        <div className="flex min-h-svh flex-col items-center bg-background px-6 py-10">
            <main className="flex w-full flex-1 items-center justify-center">
                <div className="w-full max-w-[400px]">
                    <div className="mb-8 flex flex-col items-center gap-5 text-center">
                        <Link
                            href={home()}
                            className="flex items-center gap-2.5 text-foreground"
                        >
                            <BrandMark className="size-10" />
                            <span className="text-base font-semibold tracking-tight">
                                {appName}
                            </span>
                        </Link>
                        <div className="space-y-2">
                            <h1 className="text-2xl font-semibold tracking-tight text-foreground">
                                {title}
                            </h1>
                            {description ? (
                                <p className="text-sm text-muted-foreground">
                                    {description}
                                </p>
                            ) : null}
                        </div>
                    </div>
                    {children}
                </div>
            </main>

            <p className="mt-10 text-xs text-muted-foreground">
                © {new Date().getFullYear()} {appName}
            </p>
        </div>
    );
}
