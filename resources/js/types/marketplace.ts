export type TemplateSummary = {
    slug: string;
    name: string;
    icon: string | null;
    category: string;
    categoryLabel: string;
    description: string;
    version: string;
    minRamMb: number;
};

export type TemplateInput = {
    key: string;
    label: string;
    default: string | null;
    required: boolean;
};

export type TemplateDetail = TemplateSummary & {
    inputs: TemplateInput[];
    generated: string[];
};

export type InstallServer = {
    ulid: string;
    name: string;
    memoryMb: number | null;
    enoughMemory: boolean;
};

export type TemplateVariable = {
    key: string;
    label: string;
    default: string | null;
    required: boolean;
    generate: 'password' | 'secret' | 'none';
};
