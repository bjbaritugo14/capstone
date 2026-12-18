import React, { createContext, PropsWithChildren, useContext, useEffect, useMemo, useState } from 'react';
import { ActivityIndicator, Platform, View } from 'react-native';
import * as SecureStore from 'expo-secure-store';
import { api, ApiError } from '../services/api';
import { User } from '../types';

type AuthContextValue = {
  user: User | null;
  token: string | null;
  isAuthenticated: boolean;
  login: (email: string, password: string) => Promise<void>;
  logout: () => Promise<void>;
};

const AuthContext = createContext<AuthContextValue | undefined>(undefined);
const tokenKey = 'matanao.laravel.token';

function readToken() {
  return Platform.OS === 'web' ? window.sessionStorage.getItem(tokenKey) : SecureStore.getItemAsync(tokenKey);
}

async function saveToken(token: string | null) {
  if (Platform.OS === 'web') {
    if (token) window.sessionStorage.setItem(tokenKey, token);
    else window.sessionStorage.removeItem(tokenKey);
  } else if (token) {
    await SecureStore.setItemAsync(tokenKey, token);
  } else {
    await SecureStore.deleteItemAsync(tokenKey);
  }
}

export function AuthProvider({ children }: PropsWithChildren) {
  const [user, setUser] = useState<User | null>(null);
  const [token, setToken] = useState<string | null>(null);
  const [initializing, setInitializing] = useState(true);

  useEffect(() => {
    let active = true;
    void (async () => {
      try {
        const session = await readToken();
        if (session) {
          const profile = await api.getProfile(session);
          if (active) { setUser(profile); setToken(session); }
        }
      } catch (error) {
        if (error instanceof ApiError && [401, 403].includes(error.status)) {
          await saveToken(null).catch(() => undefined);
        }
      } finally {
        if (active) setInitializing(false);
      }
    })();
    return () => { active = false; };
  }, []);

  const value = useMemo<AuthContextValue>(
    () => ({
      user,
      token,
      isAuthenticated: Boolean(token && user),
      login: async (email: string, password: string) => {
        const response = await api.login(email, password);

        if (response.user.role !== 'field_officer') {
          await api.logout(response.token).catch(() => undefined);
          throw new Error('This mobile application is available only to Field Officer accounts.');
        }

        await saveToken(response.token);
        setToken(response.token);
        setUser(response.user);
      },
      logout: async () => {
        if (token) {
          await api.logout(token).catch(() => undefined);
        }
        await saveToken(null);
        setToken(null);
        setUser(null);
      },
    }),
    [token, user]
  );

  return <AuthContext.Provider value={value}>{initializing
    ? <View style={{ flex: 1, justifyContent: 'center' }}><ActivityIndicator size="large" /></View>
    : children}</AuthContext.Provider>;
}

export function useAuth() {
  const context = useContext(AuthContext);
  if (!context) {
    throw new Error('useAuth must be used inside AuthProvider');
  }
  return context;
}
