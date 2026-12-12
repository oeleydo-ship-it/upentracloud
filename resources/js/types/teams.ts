export type TeamRole = "owner" | "admin" | "developer" | "operator" | "viewer";

export type TeamSummary = {
    ulid: string;
    name: string;
};

export type CurrentTeam = TeamSummary & {
    role: TeamRole | null;
};

export type ServerModes = {
    managed: boolean;
    ownProvider: boolean;
    byo: boolean;
};

/** A running free trial: `card` charges when it ends, `no_card` moves the team to Free. */
export type TrialStatus = {
    kind: "card" | "no_card";
    plan: string;
    endsAt: string;
    daysLeft: number;
};
