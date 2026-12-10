import React, { useEffect, useState } from 'react';
import {
  Alert,
  AlertTitle,
  Box,
  Button,
  Card,
  CardContent,
  Chip,
  Grid,
  MenuItem,
  Stack,
  TextField,
  Typography,
} from '@mui/material';
import LockOutlinedIcon from '@mui/icons-material/LockOutlined';
import HttpsOutlinedIcon from '@mui/icons-material/HttpsOutlined';
import SaveOutlinedIcon from '@mui/icons-material/SaveOutlined';
import VerifiedOutlinedIcon from '@mui/icons-material/VerifiedOutlined';
import { apiRequest, ApiResponsePayload } from '../api/client';

export const CompanyConfigTab: React.FC = () => {
  const [form, setForm] = useState({
    name: '',
    ruc_tax_id: '',
    domain: '',
    privacy_url: '',
    terms_url: '',
    app_id: '',
    app_secret: '',
    config_id: '',
    webhook_verify_token: '',
    graph_version: 'v21.0',
    default_connection_type: 'cloud_api',
    http_timeout_seconds: 15,
  });
  const [metaMeta, setMetaMeta] = useState<{
    ssl_status?: string;
    ssl_expires_at?: string | null;
    webhook_url?: string;
    app_secret_masked?: string | null;
    verify_token_masked?: string | null;
  }>({});
  const [feedback, setFeedback] = useState<ApiResponsePayload | null>(null);
  const [sslFeedback, setSslFeedback] = useState<ApiResponsePayload<any> | null>(null);
  const [saving, setSaving] = useState(false);
  const [checkingSsl, setCheckingSsl] = useState(false);

  const loadConfig = async () => {
    const res = await apiRequest<any>('/meta/config');
    if (res.success && res.data) {
      const { company, meta_config, webhook_url } = res.data;
      setForm({
        name: company?.name || '',
        ruc_tax_id: company?.ruc_tax_id || '',
        domain: company?.domain || '',
        privacy_url: company?.privacy_url || '',
        terms_url: company?.terms_url || '',
        app_id: meta_config?.app_id || '',
        app_secret: '',
        config_id: meta_config?.config_id || '',
        webhook_verify_token: '',
        graph_version: meta_config?.graph_version || 'v21.0',
        default_connection_type: meta_config?.default_connection_type || 'cloud_api',
        http_timeout_seconds: meta_config?.http_timeout_seconds || 15,
      });
      setMetaMeta({
        ssl_status: company?.ssl_status,
        ssl_expires_at: company?.ssl_expires_at,
        webhook_url,
        app_secret_masked: meta_config?.app_secret_masked,
        verify_token_masked: meta_config?.verify_token_masked,
      });
    }
  };

  useEffect(() => {
    loadConfig();
  }, []);

  const handleSave = async (e: React.FormEvent) => {
    e.preventDefault();
    setSaving(true);
    setFeedback(null);
    const res = await apiRequest('/meta/config', {
      method: 'PUT',
      body: JSON.stringify(form),
    });
    setSaving(false);
    setFeedback(res);
    if (res.success) {
      loadConfig();
    }
  };

  const handleCheckSsl = async () => {
    setCheckingSsl(true);
    setSslFeedback(null);
    const res = await apiRequest<any>('/meta/config/check-ssl', {
      method: 'POST',
      body: JSON.stringify({ domain: form.domain }),
    });
    setCheckingSsl(false);
    setSslFeedback(res);
    if (res.success) {
      loadConfig();
    }
  };

  return (
    <Stack spacing={3}>
      <Alert severity="info" icon={<LockOutlinedIcon />}>
        <AlertTitle>Configuración 100% desde Frontend con Cifrado AES-256-CBC</AlertTitle>
        Cada empresa administra sus propias llaves de Meta aquí. El <strong>App Secret</strong> y el{' '}
        <strong>Verify Token</strong> se cifran en PostgreSQL y jamás se devuelven en texto plano.
      </Alert>

      {feedback && (
        <Alert severity={feedback.success ? 'success' : 'error'}>
          <AlertTitle>
            {feedback.success ? 'Guardado' : `Error (${feedback.error_code})`}
          </AlertTitle>
          {feedback.message}
          {feedback.action_hint && (
            <Typography variant="caption" display="block" sx={{ mt: 0.5 }}>
              Recomendación: {feedback.action_hint}
            </Typography>
          )}
        </Alert>
      )}

      <Box component="form" onSubmit={handleSave}>
        <Grid container spacing={3}>
          <Grid size={{ xs: 12, md: 6 }}>
            <Card>
              <CardContent>
                <Typography variant="h6" gutterBottom>
                  1. Datos de Empresa, Dominio y Certificado SSL
                </Typography>
                <Stack spacing={2} sx={{ mt: 2 }}>
                  <TextField
                    label="Razón Social / Empresa"
                    value={form.name}
                    onChange={(e) => setForm({ ...form, name: e.target.value })}
                    required
                    fullWidth
                  />
                  <TextField
                    label="RUC / Identificación Fiscal"
                    value={form.ruc_tax_id}
                    onChange={(e) => setForm({ ...form, ruc_tax_id: e.target.value })}
                    fullWidth
                  />
                  <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} alignItems="flex-start">
                    <TextField
                      label="Dominio Público HTTPS"
                      placeholder="api.miempresa.com"
                      value={form.domain}
                      onChange={(e) => setForm({ ...form, domain: e.target.value })}
                      helperText="Meta exige HTTPS con certificado válido (Let's Encrypt, Cloudflare, DigiCert)."
                      fullWidth
                    />
                    <Button
                      variant="outlined"
                      color="primary"
                      startIcon={<HttpsOutlinedIcon />}
                      onClick={handleCheckSsl}
                      disabled={checkingSsl}
                      sx={{ minWidth: 165, mt: { sm: 0.5 }, height: 48 }}
                    >
                      {checkingSsl ? 'Validando...' : 'Validar SSL'}
                    </Button>
                  </Stack>

                  {metaMeta.ssl_status && (
                    <Stack direction="row" spacing={1} alignItems="center" flexWrap="wrap">
                      <Chip
                        icon={<VerifiedOutlinedIcon />}
                        label={`Estado SSL: ${metaMeta.ssl_status.toUpperCase()}`}
                        color={metaMeta.ssl_status === 'valid' ? 'success' : 'warning'}
                        size="small"
                      />
                      {metaMeta.webhook_url && (
                        <Chip label={`Webhook: ${metaMeta.webhook_url}`} size="small" variant="outlined" />
                      )}
                    </Stack>
                  )}

                  {sslFeedback && (
                    <Alert severity={sslFeedback.success ? 'success' : 'warning'}>
                      {sslFeedback.message}
                      {sslFeedback.data?.valid_until && (
                        <Typography variant="caption" display="block">
                          Válido hasta: {sslFeedback.data.valid_until} · Emisor: {sslFeedback.data.issuer}
                        </Typography>
                      )}
                    </Alert>
                  )}

                  <TextField
                    label="URL Política de Privacidad (Obligatoria para App Review)"
                    type="url"
                    value={form.privacy_url}
                    onChange={(e) => setForm({ ...form, privacy_url: e.target.value })}
                    fullWidth
                  />
                  <TextField
                    label="URL Términos de Servicio"
                    type="url"
                    value={form.terms_url}
                    onChange={(e) => setForm({ ...form, terms_url: e.target.value })}
                    fullWidth
                  />
                </Stack>
              </CardContent>
            </Card>
          </Grid>

          <Grid size={{ xs: 12, md: 6 }}>
            <Card>
              <CardContent>
                <Typography variant="h6" gutterBottom>
                  2. Credenciales Meta for Developers (Cifradas)
                </Typography>
                <Stack spacing={2} sx={{ mt: 2 }}>
                  <TextField
                    label="Meta App ID"
                    value={form.app_id}
                    onChange={(e) => setForm({ ...form, app_id: e.target.value })}
                    fullWidth
                  />
                  <TextField
                    label="Meta App Secret (dejar vacío para mantener el actual)"
                    type="password"
                    placeholder={metaMeta.app_secret_masked || 'Ingresa App Secret'}
                    value={form.app_secret}
                    onChange={(e) => setForm({ ...form, app_secret: e.target.value })}
                    helperText={
                      metaMeta.app_secret_masked
                        ? `Actual cifrado en BD: ${metaMeta.app_secret_masked}`
                        : 'Aún no configurado.'
                    }
                    fullWidth
                  />
                  <TextField
                    label="Facebook Login for Business Config ID"
                    value={form.config_id}
                    onChange={(e) => setForm({ ...form, config_id: e.target.value })}
                    fullWidth
                  />
                  <TextField
                    label="Webhook Verify Token (dejar vacío para mantener)"
                    type="password"
                    placeholder={metaMeta.verify_token_masked || 'Token secreto de verificación'}
                    value={form.webhook_verify_token}
                    onChange={(e) => setForm({ ...form, webhook_verify_token: e.target.value })}
                    helperText={
                      metaMeta.verify_token_masked
                        ? `Actual cifrado en BD: ${metaMeta.verify_token_masked}`
                        : 'Usado en GET /api/meta/webhook'
                    }
                    fullWidth
                  />
                  <Grid container spacing={2}>
                    <Grid size={{ xs: 12, sm: 4 }}>
                      <TextField
                        label="Graph API"
                        value={form.graph_version}
                        onChange={(e) => setForm({ ...form, graph_version: e.target.value })}
                        fullWidth
                      />
                    </Grid>
                    <Grid size={{ xs: 12, sm: 4 }}>
                      <TextField
                        select
                        label="Modo por defecto"
                        value={form.default_connection_type}
                        onChange={(e) => setForm({ ...form, default_connection_type: e.target.value })}
                        fullWidth
                      >
                        <MenuItem value="cloud_api">Cloud API (80+ mps)</MenuItem>
                        <MenuItem value="coexistence">Coexistencia (20 mps)</MenuItem>
                      </TextField>
                    </Grid>
                    <Grid size={{ xs: 12, sm: 4 }}>
                      <TextField
                        type="number"
                        label="Timeout (seg)"
                        value={form.http_timeout_seconds}
                        onChange={(e) => setForm({ ...form, http_timeout_seconds: Number(e.target.value) })}
                        slotProps={{ htmlInput: { min: 5, max: 60 } }}
                        fullWidth
                      />
                    </Grid>
                  </Grid>
                </Stack>
              </CardContent>
            </Card>
          </Grid>
        </Grid>

        <Box sx={{ mt: 3, display: 'flex', justifyContent: 'flex-end' }}>
          <Button type="submit" variant="contained" size="large" startIcon={<SaveOutlinedIcon />} disabled={saving}>
            {saving ? 'Cifrando y guardando...' : 'Guardar Configuración de Empresa'}
          </Button>
        </Box>
      </Box>
    </Stack>
  );
};
