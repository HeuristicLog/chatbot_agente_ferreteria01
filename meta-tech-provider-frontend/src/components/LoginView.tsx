import React, { useState } from 'react';
import {
  Alert,
  AlertTitle,
  Avatar,
  Box,
  Button,
  Card,
  CardContent,
  Chip,
  Grid,
  IconButton,
  InputAdornment,
  List,
  ListItem,
  ListItemIcon,
  ListItemText,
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
import CheckCircleOutlineRoundedIcon from '@mui/icons-material/CheckCircleOutlineRounded';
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
  const [errorState, setErrorState] = useState<{ message: string; hint?: string | null; code?: string | null } | null>(
    null
  );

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
        minHeight: '100dvh',
        display: 'grid',
        placeItems: 'center',
        p: { xs: 1.5, sm: 3 },
        background: 'radial-gradient(circle at 15% 15%, #115E59 0%, #0F172A 55%, #020617 100%)',
      }}
    >
      <Grid container maxWidth={1020} spacing={3} alignItems="center">
        {/* Hero informativo (solo visible en md+ para que en móvil el login quede arriba libre del teclado) */}
        <Grid size={{ xs: 12, md: 6 }} sx={{ display: { xs: 'none', md: 'block' }, color: '#FFFFFF', pr: 2 }}>
          <Stack spacing={2.5}>
            <Chip
              icon={<VerifiedUserOutlinedIcon sx={{ color: '#5EEAD4 !important' }} />}
              label="Octimel · Meta Tech Provider by Heuristiclog"
              sx={{
                alignSelf: 'flex-start',
                bgcolor: 'rgba(20, 184, 166, 0.16)',
                color: '#99F6E4',
                border: '1px solid rgba(94, 234, 212, 0.25)',
              }}
            />
            <Typography variant="h4" fontWeight={800} lineHeight={1.15}>
              Octimel conecta tu empresa a WhatsApp Business API con seguridad de clase mundial.
            </Typography>
            <Typography variant="body1" sx={{ color: 'rgba(226, 232, 240, 0.8)' }}>
              Gestiona múltiples clientes, plantillas aprobadas, Cloud API y Coexistencia (20 mps) desde una sola
              consola moderna.
            </Typography>
            <List dense sx={{ color: 'rgba(226, 232, 240, 0.9)' }}>
              {[
                'Secretos y tokens cifrados AES-256-CBC + HMAC-SHA256 en PostgreSQL',
                'Colas nativas de Laravel en PostgreSQL (sin dependencia de Redis)',
                'Wrapper universal de errores Meta, Red, SSL y Timeouts',
                'Protección OWASP: Anti-SSRF, Anti-IDOR, Rate Limiting y HSTS',
              ].map((txt) => (
                <ListItem key={txt} disableGutters>
                  <ListItemIcon sx={{ minWidth: 32 }}>
                    <CheckCircleOutlineRoundedIcon sx={{ color: '#2DD4BF', fontSize: 20 }} />
                  </ListItemIcon>
                  <ListItemText primary={txt} primaryTypographyProps={{ fontSize: 14 }} />
                </ListItem>
              ))}
            </List>
          </Stack>
        </Grid>

        {/* Tarjeta de Login / Registro */}
        <Grid size={{ xs: 12, md: 6 }}>
          <Card
            sx={{
              width: '100%',
              maxWidth: 460,
              mx: 'auto',
              borderRadius: 4,
              boxShadow: '0 25px 60px rgba(0, 0, 0, 0.45)',
            }}
          >
            <CardContent sx={{ p: { xs: 2.5, sm: 4 } }}>
              <Stack spacing={2.5}>
                <Stack direction="row" spacing={1.5} alignItems="center">
                  <Avatar
                    variant="rounded"
                    sx={{
                      width: 44,
                      height: 44,
                      borderRadius: 2.5,
                      background: 'linear-gradient(135deg, #0D7A6F 0%, #095A52 100%)',
                    }}
                  >
                    <LockOutlinedIcon />
                  </Avatar>
                  <Box>
                    <Typography variant="h6" lineHeight={1.2}>
                      Octimel
                    </Typography>
                    <Typography variant="caption" color="text.secondary">
                      Plataforma WhatsApp Business · Heuristiclog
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
                  sx={{ bgcolor: '#F1F5F9', borderRadius: 2.5, p: 0.5, minHeight: 42 }}
                >
                  <Tab label="Iniciar Sesión" value="login" sx={{ borderRadius: 2, minHeight: 36 }} />
                  <Tab label="Nueva Empresa" value="register" sx={{ borderRadius: 2, minHeight: 36 }} />
                </Tabs>

                {errorState && (
                  <Alert severity="error" role="alert" aria-live="polite" sx={{ borderRadius: 2.5 }}>
                    <AlertTitle>
                      Acceso denegado {errorState.code ? `(${errorState.code})` : ''}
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

                    <Button type="submit" variant="contained" size="large" disabled={loading} fullWidth sx={{ py: 1.35 }}>
                      {loading
                        ? 'Verificando credenciales...'
                        : mode === 'login'
                          ? 'Entrar a la Consola'
                          : 'Registrar Empresa y Entrar'}
                    </Button>
                  </Stack>
                </Box>

                {mode === 'login' && (
                  <Box sx={{ p: 1.5, borderRadius: 2.5, bgcolor: '#F8FAFC', border: '1px dashed #CBD5E1', textAlign: 'center' }}>
                    <Typography variant="caption" color="text.secondary">
                      Cuenta demo lista: <strong>admin@castor.ec</strong> / <strong>Castor2026!</strong>
                    </Typography>
                  </Box>
                )}
              </Stack>
            </CardContent>
          </Card>
        </Grid>
      </Grid>
    </Box>
  );
};
