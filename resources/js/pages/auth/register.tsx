import { Form, Head } from "@inertiajs/react";
import { ArrowRight } from "lucide-react";
import GitHubSignIn from "@/components/github-sign-in";
import InputError from "@/components/input-error";
import PasswordInput from "@/components/password-input";
import TextLink from "@/components/text-link";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Spinner } from "@/components/ui/spinner";
import { login } from "@/routes";
import { store } from "@/routes/register";

type Props = {
    passwordRules: string;
    githubSignIn?: boolean;
};

export default function Register({ passwordRules, githubSignIn }: Props) {
    return (
        <>
            <Head title="Register" />
            {githubSignIn ? <GitHubSignIn label="Sign up with GitHub" /> : null}
            <Form
                {...store.form()}
                resetOnSuccess={["password", "password_confirmation"]}
                disableWhileProcessing
                className="flex flex-col gap-8"
            >
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-5">
                            <div className="grid gap-2">
                                <Label htmlFor="name">Name</Label>
                                <Input
                                    id="name"
                                    type="text"
                                    required
                                    autoFocus
                                    tabIndex={1}
                                    autoComplete="name"
                                    name="name"
                                    placeholder="Ada Lovelace"
                                    className="h-10"
                                />
                                <InputError
                                    message={errors.name}
                                    className="mt-2"
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="email">Work email</Label>
                                <Input
                                    id="email"
                                    type="email"
                                    required
                                    tabIndex={2}
                                    autoComplete="email"
                                    name="email"
                                    placeholder="you@company.com"
                                    className="h-10"
                                />
                                <InputError message={errors.email} />
                            </div>

                            <div className="grid gap-5 sm:grid-cols-2 sm:gap-3">
                                <div className="grid content-start gap-2">
                                    <Label htmlFor="password">Password</Label>
                                    <PasswordInput
                                        id="password"
                                        required
                                        tabIndex={3}
                                        autoComplete="new-password"
                                        name="password"
                                        placeholder="Password"
                                        passwordrules={passwordRules}
                                        className="h-10"
                                    />
                                    <InputError message={errors.password} />
                                </div>

                                <div className="grid content-start gap-2">
                                    <Label htmlFor="password_confirmation">
                                        Confirm password
                                    </Label>
                                    <PasswordInput
                                        id="password_confirmation"
                                        required
                                        tabIndex={4}
                                        autoComplete="new-password"
                                        name="password_confirmation"
                                        placeholder="Repeat it"
                                        passwordrules={passwordRules}
                                        className="h-10"
                                    />
                                    <InputError
                                        message={errors.password_confirmation}
                                    />
                                </div>
                            </div>

                            <Button
                                type="submit"
                                size="lg"
                                className="mt-1 h-11 w-full text-[15px]"
                                tabIndex={5}
                                data-test="register-user-button"
                            >
                                {processing ? <Spinner /> : null}
                                Create account
                                {!processing && <ArrowRight />}
                            </Button>
                        </div>

                        <div className="border-t pt-6 text-center text-sm text-muted-foreground">
                            Already have an account?{" "}
                            <TextLink
                                href={login()}
                                tabIndex={6}
                                className="font-medium text-primary no-underline hover:underline"
                            >
                                Log in
                            </TextLink>
                        </div>
                    </>
                )}
            </Form>
        </>
    );
}

Register.layout = {
    title: "Create your account",
    description:
        "Start deploying in minutes. Bring your own server or use ours.",
};
