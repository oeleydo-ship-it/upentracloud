import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vite-plus/test';
import { AdminLoginCard } from '@/components/upentra/admin-login-card';
import type { AdminLogin } from '@/types/apps';

const login = (overrides: Partial<AdminLogin> = {}): AdminLogin => ({
    setup: 'credentials',
    url: 'https://crm.example.test/crm',
    username: 'Administrator',
    usernameLabel: 'Username',
    password: 'S3cretPassw0rd',
    hasPassword: true,
    passwordLabel: 'Password',
    note: null,
    ...overrides,
});

describe('AdminLoginCard', () => {
    it('shows the login URL and username, and hides the password until revealed', () => {
        render(<AdminLoginCard login={login()} />);

        expect(screen.getByText('Admin login')).toBeTruthy();
        expect(
            screen.getAllByText('https://crm.example.test/crm'),
        ).toHaveLength(1);
        expect(screen.getByText('Administrator')).toBeTruthy();
        expect(screen.queryByText('S3cretPassw0rd')).toBeNull();

        fireEvent.click(screen.getByLabelText('Show Password'));

        expect(screen.getByText('S3cretPassw0rd')).toBeTruthy();
        expect(screen.getByLabelText('Copy Password')).toBeTruthy();
    });

    it('tells members who cannot see secrets to ask an admin', () => {
        render(<AdminLoginCard login={login({ password: null })} />);

        expect(screen.queryByLabelText('Show Password')).toBeNull();
        expect(screen.getByText(/your role can't see it/)).toBeTruthy();
    });

    it('says to create the account on first visit instead of showing credentials', () => {
        render(
            <AdminLoginCard
                login={login({
                    setup: 'first_visit',
                    username: null,
                    password: null,
                    hasPassword: false,
                    note: 'Register your account on first visit.',
                })}
            />,
        );

        expect(
            screen.getByText('Create the admin account on first visit.'),
        ).toBeTruthy();
        expect(
            screen.getByText('Register your account on first visit.'),
        ).toBeTruthy();
        expect(screen.getByText('Open the app')).toBeTruthy();
        expect(screen.queryByText('Login URL')).toBeNull();
    });
});
