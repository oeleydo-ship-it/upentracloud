import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export type CredentialField = { key: string; label: string; secret: boolean };

export const DEFAULT_CREDENTIAL_FIELDS: CredentialField[] = [
    { key: 'token', label: 'API token', secret: true },
];

const credentialHelp: Record<string, string> = {
    digitalocean:
        'Create a personal access token with read and write scope under API → Tokens.',
    hetzner:
        'In your Hetzner Cloud project open Security → API tokens and create a read & write token.',
    contabo:
        'In the Contabo Customer Control Panel open API (my.contabo.com/api/details). Copy the Client ID and Client Secret and set an API password. The API user is the email you sign in to Contabo with.',
    fake: 'Local development only. Any value works.',
};

/** The inputs a provider account is connected with: one token, or Contabo's four API credentials. */
export function ProviderCredentialFields({
    type,
    fields,
    errors,
    idPrefix = 'provider',
}: {
    type: string;
    fields?: CredentialField[];
    errors: Record<string, string | undefined>;
    idPrefix?: string;
}) {
    const list = fields && fields.length > 0 ? fields : DEFAULT_CREDENTIAL_FIELDS;
    const single = list.length === 1;

    return (
        <div className="grid gap-4 sm:col-span-2 sm:grid-cols-2">
            {list.map((field) => (
                <div
                    key={field.key}
                    className={single ? 'grid gap-2 sm:col-span-2' : 'grid gap-2'}
                >
                    <Label htmlFor={`${idPrefix}-${field.key}`}>
                        {field.label}
                    </Label>
                    <Input
                        id={`${idPrefix}-${field.key}`}
                        name={field.key}
                        type={field.secret ? 'password' : 'text'}
                        autoComplete="off"
                        spellCheck={false}
                        required
                    />
                    {field.key !== 'token' ? (
                        <InputError message={errors[field.key]} />
                    ) : null}
                </div>
            ))}
            <div className="grid gap-1 sm:col-span-2">
                <p className="text-xs text-muted-foreground">
                    {credentialHelp[type] ?? ''}{' '}
                    {single ? 'Tokens are' : 'Credentials are'} encrypted and
                    never shown again.
                </p>
                <InputError message={errors.token} />
            </div>
        </div>
    );
}

export function credentialsVerb(fields?: CredentialField[]): string {
    return fields && fields.length > 1 ? 'credentials' : 'token';
}
