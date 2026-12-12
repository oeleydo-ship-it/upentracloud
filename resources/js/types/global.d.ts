import type { Auth } from "@/types/auth";
import type {
    CurrentTeam,
    ServerModes,
    TeamSummary,
    TrialStatus,
} from "@/types/teams";

declare module "react" {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module "@inertiajs/core" {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            sidebarOpen: boolean;
            currentTeam: CurrentTeam | null;
            teams: TeamSummary[];
            serverModes: ServerModes | null;
            isSuperAdmin: boolean;
            trialBanner: (TrialStatus & { billingUrl: string }) | null;
            hasDocker?: boolean;
            [key: string]: unknown;
        };
    }
}
