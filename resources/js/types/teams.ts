export type TeamRole = 'owner' | 'admin' | 'developer' | 'operator' | 'viewer';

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
