import { Form, Head } from '@inertiajs/react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export default function CreateTeam() {
    return (
        <>
            <Head title="Create team" />
            <div className="flex flex-1 flex-col gap-6 p-6 lg:p-8">
                <div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Create team
                    </h1>
                    <p className="mt-1 max-w-prose text-muted-foreground">
                        A team shares servers, apps and billing. You'll be its
                        owner and can invite people next.
                    </p>
                </div>

                <Form
                    action="/teams"
                    method="post"
                    className="flex max-w-md flex-col gap-4 rounded-lg border bg-card p-6"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="name">Team name</Label>
                                <Input
                                    id="name"
                                    name="name"
                                    required
                                    maxLength={80}
                                    autoFocus
                                    placeholder="Acme Studio"
                                />
                                <InputError message={errors.name} />
                            </div>
                            <div>
                                <Button disabled={processing}>
                                    Create team
                                </Button>
                            </div>
                        </>
                    )}
                </Form>
            </div>
        </>
    );
}

CreateTeam.layout = {
    breadcrumbs: [{ title: 'Create team', href: '/teams/create' }],
};
