import BrandMark, { useAppName } from '@/components/brand-mark';

export default function AppLogo() {
    const appName = useAppName();

    return (
        <>
            <BrandMark className="size-8 bg-sidebar-accent" />
            <div className="ml-1 grid flex-1 text-left">
                <span className="truncate text-[15px] leading-tight font-semibold tracking-tight">
                    {appName}
                </span>
            </div>
        </>
    );
}
