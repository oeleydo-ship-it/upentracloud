import { Form, Head } from '@inertiajs/react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';

type Invitation = {
    ulid: string;
    teamName: string;
    role: string;
    email: string;
    expired: boolean;
};

export default function AcceptInvitation({
    invitation,
    token,
}: {
    invitation: Invitation;
    token: string;
}) {
    return (
        <>
            <Head title={`Join ${invitation.teamName}`} />
            <div className="flex flex-1 items-start p-6 lg:p-8">
                <section className="flex max-w-md flex-col gap-4 rounded-lg border bg-card p-6">
                    <h1 className="text-xl font-semibold tracking-tight">
                        Join {invitation.teamName}
                    </h1>
                    {invitation.expired ? (
                        <p className="text-muted-foreground">
                            This invitation has expired. Ask a team admin to
                            send a new one.
                        </p>
                    ) : (
                        <>
                            <p className="text-muted-foreground">
                                You've been invited as{' '}
                                {invitation.role.toLowerCase()}. The invitation
                                was sent to{' '}
                                <span className="text-foreground">
                                    {invitation.email}
                                </span>
                                .
                            </p>
                            <Form
                                action={`/invitations/${invitation.ulid}/accept`}
                                method="post"
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <input
                                            type="hidden"
                                            name="token"
                                            value={token}
                                        />
                                        <InputError message={errors.token} />
                                        <Button disabled={processing}>
                                            Accept invitation
                                        </Button>
                                    </>
                                )}
                            </Form>
                        </>
                    )}
                </section>
            </div>
        </>
    );
}
