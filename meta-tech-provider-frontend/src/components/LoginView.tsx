import React, { useState } from 'react';
import {
  Alert,
  AlertTitle,
  Box,
  Button,
  Card,
  CardContent,
  Chip,
  IconButton,
  InputAdornment,
  Stack,
  Tab,
  Tabs,
  TextField,
  Typography,
} from '@mui/material';
import LockOutlinedIcon from '@mui/icons-material/LockOutlined';
import VisibilityOutlinedIcon from '@mui/icons-material/VisibilityOutlined';
import VisibilityOffOutlinedIcon from '@mui/icons-material/VisibilityOffOutlined';
import VerifiedUserOutlinedIcon from '@mui/icons-material/VerifiedUserOutlined';
import { apiRequest, setAuthToken } from '../api/client';

interface LoginViewProps {
  onAuthenticated: (user: any) => void;
}

export const LoginView: React.FC<LoginViewProps> = ({ onAuthenticated }) => {
  const [mode, setMode] = useState<'login' | 'register'>('login');
  const [email, setEmail] = useState('admin@castor.ec');
  const [password, setPassword] = useState('Castor2026!');
  const [companyName, setCompanyName] = useState('');
  const [fullName, setFullName] = useState('');
  const [domain, setDomain] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [touched, setTouched] = useState<{ email?: boolean; password?: boolean }>({});
  const [loading, setLoading] = useState(false);
  const [errorState, setErrorState] = useState<{ message: string; hint?: string | null; code?: string | null } | null>(null);

  // Validación post-interacción (Modern Web Guidance: validate-input-after-interaction)
  const emailInvalid = Boolean(touched.email && (!email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)));
  const passwordInvalid = Boolean(touched.password && password.length < (mode === 'register' ? 8 : 6));

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setTouched({ email: true, password: true });
    setErrorState(null);

    if (!email || !password) {
      setErrorState({
        message: 'Ingresa tu correo electrónico y contraseña.',
        code: 'VALIDATION_ERROR',
      });
      return;
    }

    setLoading(true);
    const endpoint = mode === 'login' ? '/auth/login' : '/auth/register';
    const body =
      mode === 'login'
        ? { email, password }
        : { company_name: companyName, name: fullName, email, password, domain: domain || undefined };

    const res = await apiRequest<{ token: string; user: any }>(endpoint, {
      method: 'POST',
      body: JSON.stringify(body),
    });

    setLoading(false);

    if (!res.success || !res.data?.token) {
      setErrorState({
        message: res.message,
        hint: res.action_hint,
        code: res.error_code,
      });
      return;
    }

    setAuthToken(res.data.token);
    onAuthenticated(res.data.user);
  };

  return (
    <Box
      sx={{
        minHeight: '100vh',
        display: 'grid',
        placeItems: 'center',
        px: 2,
        py: 4,
        background: 'linear-gradient(135deg, #0F172A 0%, #115E59 55%, #0F766E 100%)',
      }}
    >
      <Card sx={{ width: '100%', maxWidth: 460, borderRadius: 4, boxShadow: '0 24px 60px rgba(0,0,0,0.3)' }}>
        <CardContent sx={{ p: { xs: 3, sm: 4 } }}>
          <Stack spacing={2.5}>
            <Stack direction="row" spacing={1.5} alignItems="center">
              <Box
                sx={{
                  width: 44,
                  height: 44,
                  borderRadius: 2.5,
                  bgcolor: 'primary.main',
                  color: '#fff',
                  display: 'grid',
                  placeItems: 'center',
                }}
              >
                <LockOutlinedIcon />
              </Box>
              <Box>
                <Typography variant="h6" lineHeight={1.2}>
                  Meta Tech Provider SaaS
                </Typography>
                <Typography variant="body2" color="text.secondary">
                  Consola Multi-Empresa · WhatsApp Cloud API &amp; Coexistencia
                </Typography>
              </Box>
            </Stack>

            <Tabs
              value={mode}
              onChange={(_, v) => {
                setMode(v);
                setErrorState(null);
              }}
              variant="fullWidth"
              aria-label="Modo de acceso"
            >
              <Tab label="Iniciar Sesión" value="login" />
              <Tab label="Registrar Empresa" value="register" />
            </Tabs>

            {errorState && (
              <Alert severity="error" role="alert" aria-live="polite">
                <AlertTitle>
                  Error de acceso {errorState.code ? `(${errorState.code})` : ''}
                </AlertTitle>
                {errorState.message}
                {errorState.hint && (
                  <Typography variant="caption" display="block" sx={{ mt: 0.5, fontWeight: 600 }}>
                    Sugerencia: {errorState.hint}
                  </Typography>
                )}
              </Alert>
            )}

            <Box component="form" onSubmit={handleSubmit} noValidate>
              <Stack spacing={2}>
                {mode === 'register' && (
                  <>
                    <TextField
                      id="company-name"
                      name="organization"
                      label="Nombre de la Empresa"
                      value={companyName}
                      onChange={(e) => setCompanyName(e.target.value)}
                      required
                      fullWidth
                      autoComplete="organization"
                    />
                    <TextField
                      id="full-name"
                      name="name"
                      label="Nombre del Administrador"
                      value={fullName}
                      onChange={(e) => setFullName(e.target.value)}
                      required
                      fullWidth
                      autoComplete="name"
                    />
                    <TextField
                      id="company-domain"
                      name="domain"
                      label="Dominio HTTPS (opcional)"
                      placeholder="api.miempresa.com"
                      value={domain}
                      onChange={(e) => setDomain(e.target.value)}
                      fullWidth
                    />
                  </>
                )}

                <TextField
                  id="email"
                  name="email"
                  type="email"
                  label="Correo corporativo"
                  value={email}
                  onChange={(e) => setEmail(e.target.value)}
                  onBlur={() => setTouched((t) => ({ ...t, email: true }))}
                  error={emailInvalid}
                  helperText={emailInvalid ? 'Ingresa un correo válido en formato usuario@empresa.com.' : ' '}
                  required
                  fullWidth
                  autoComplete="username"
                  slotProps={{
                    htmlInput: {
                      spellCheck: false,
                      enterKeyHint: 'next',
                    },
                  }}
                />

                <TextField
                  id="password"
                  name="password"
                  type={showPassword ? 'text' : 'password'}
                  label="Contraseña"
                  value={password}
                  onChange={(e) => setPassword(e.target.value)}
                  onBlur={() => setTouched((t) => ({ ...t, password: true }))}
                  error={passwordInvalid}
                  helperText={
                    passwordInvalid
                      ? `La contraseña debe tener al menos ${mode === 'register' ? 8 : 6} caracteres.`
                      : ' '
                  }
                  required
                  fullWidth
                  autoComplete={mode === 'login' ? 'current-password' : 'new-password'}
                  slotProps={{
                    htmlInput: {
                      enterKeyHint: 'done',
                    },
                    input: {
                      endAdornment: (
                        <InputAdornment position="end">
                          <IconButton
                            aria-label={showPassword ? 'Ocultar contraseña' : 'Mostrar contraseña'}
                            onClick={() => setShowPassword((s) => !s)}
                            edge="end"
                          >
                            {showPassword ? <VisibilityOffOutlinedIcon /> : <VisibilityOutlinedIcon />}
                          </IconButton>
                        </InputAdornment>
                      ),
                    },
                  }}
                />

                <Button
                  type="submit"
                  variant="contained"
                  size="large"
                  disabled={loading}
                  fullWidth
                  sx={{ py: 1.3 }}
                >
                  {loading
                    ? 'Verificando credenciales...'
                    : mode === 'login'
                      ? 'Iniciar Sesión Segura'
                      : 'Crear Empresa y Entrar'}
                </Button>
              </Stack>
            </Box>

            <Stack
              direction="row"
              spacing={1}
              alignItems="center"
              justifyContent="space-between"
              sx={{ pt: 1, borderTop: '1px solid #E2E8F0' }}
            >
              <Chip
                icon={<VerifiedUserOutlinedIcon />}
                label="AES-256 + Sanctum + Anti-BruteForce"
                size="small"
                color="primary"
                variant="outlined"
              />
              {mode === 'login' && (
                <Typography variant="caption" color="text.secondary">
                  Demo: admin@castor.ec / Castor2026!
                </Typography>
              )}
            </Stack>
          </Stack>
        </CardContent>
      </Card>
    </Box>
  );
};
