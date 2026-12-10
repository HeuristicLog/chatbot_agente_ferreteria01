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
  Table,
  TableBody,
  TableCell,
  TableContainer,
  TableHead,
  TableRow,
  TextField,
  Typography,
} from '@mui/material';
import PublishOutlinedIcon from '@mui/icons-material/PublishOutlined';
import SyncOutlinedIcon from '@mui/icons-material/SyncOutlined';
import SaveOutlinedIcon from '@mui/icons-material/SaveOutlined';
import { apiRequest, ApiResponsePayload } from '../api/client';
import { ChannelItem } from './ChannelsTab';

interface TemplateItem {
  id: number;
  name: string;
  category: string;
  language: string;
  status: string;
  meta_template_id: string | null;
  rejection_reason: string | null;
  components_json: any[];
}

export const TemplatesTab: React.FC<{ channels: ChannelItem[] }> = ({ channels }) => {
  const [templates, setTemplates] = useState<TemplateItem[]>([]);
  const [channelId, setChannelId] = useState<number | ''>('');
  const [name, setName] = useState('notificacion_pedido_castor');
  const [category, setCategory] = useState('UTILITY');
  const [language, setLanguage] = useState('es');
  const [headerText, setHeaderText] = useState('Ferretería Castor');
  const [bodyText, setBodyText] = useState(
    'Hola {{1}}, tu pedido #{{2}} ha sido confirmado y está listo para despacho.'
  );
  const [footerText, setFooterText] = useState('Gracias por confiar en nosotros');
  const [examplesText, setExamplesText] = useState('Kevin, ORD-2026-01');
  const [feedback, setFeedback] = useState<ApiResponsePayload | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    if (channels.length > 0 && channelId === '') {
      setChannelId(channels[0].id);
    }
  }, [channels, channelId]);

  const loadTemplates = async () => {
    const res = await apiRequest<TemplateItem[]>('/meta/templates');
    if (res.success && Array.isArray(res.data)) {
      setTemplates(res.data);
    }
  };

  useEffect(() => {
    loadTemplates();
  }, []);

  const handleCreate = async (publishNow: boolean) => {
    if (!channelId) return;
    setBusy(true);
    setFeedback(null);
    const bodyExamples = examplesText
      .split(',')
      .map((s) => s.trim())
      .filter(Boolean);

    const res = await apiRequest('/meta/templates', {
      method: 'POST',
      body: JSON.stringify({
        whatsapp_channel_id: channelId,
        name: name.toLowerCase().replace(/[^a-z0-9_]/g, '_'),
        category,
        language,
        header_text: headerText || null,
        body_text: bodyText,
        body_examples: bodyExamples,
        footer_text: footerText || null,
        publish_now: publishNow,
      }),
    });
    setBusy(false);
    setFeedback(res);
    if (res.success) {
      loadTemplates();
    }
  };

  const handlePublishExisting = async (id: number) => {
    setBusy(true);
    setFeedback(null);
    const res = await apiRequest(`/meta/templates/${id}/publish`, { method: 'POST' });
    setBusy(false);
    setFeedback(res);
    if (res.success) {
      loadTemplates();
    }
  };

  const handleSync = async () => {
    setBusy(true);
    setFeedback(null);
    const res = await apiRequest('/meta/templates/sync', {
      method: 'POST',
      body: JSON.stringify({ channel_id: channelId || undefined }),
    });
    setBusy(false);
    setFeedback(res);
    if (res.success) {
      loadTemplates();
    }
  };

  const statusColor = (status: string): 'success' | 'warning' | 'error' | 'default' => {
    if (status === 'APPROVED') return 'success';
    if (status === 'PENDING') return 'warning';
    if (status === 'REJECTED') return 'error';
    return 'default';
  };

  return (
    <Stack spacing={3}>
      {feedback && (
        <Alert severity={feedback.success ? 'success' : 'error'}>
          <AlertTitle>
            {feedback.success
              ? `Listo (${feedback.duration_ms ?? 0} ms)`
              : `Error ${feedback.error_code} · Origen: ${feedback.source}`}
          </AlertTitle>
          {feedback.message}
          {feedback.action_hint && (
            <Typography variant="caption" display="block" sx={{ mt: 0.5 }}>
              Acción recomendada: {feedback.action_hint}
            </Typography>
          )}
        </Alert>
      )}

      <Grid container spacing={3}>
        <Grid size={{ xs: 12, md: 7 }}>
          <Card>
            <CardContent>
              <Typography variant="h6" gutterBottom>
                Ingresar y Publicar Plantilla de WhatsApp (Video 2 App Review)
              </Typography>
              <Stack spacing={2} sx={{ mt: 2 }}>
                <Grid container spacing={2}>
                  <Grid size={{ xs: 12, sm: 6 }}>
                    <TextField
                      select
                      label="Canal WhatsApp"
                      value={channelId}
                      onChange={(e) => setChannelId(Number(e.target.value))}
                      fullWidth
                    >
                      {channels.map((c) => (
                        <MenuItem key={c.id} value={c.id}>
                          {c.business_name} ({c.connection_type})
                        </MenuItem>
                      ))}
                    </TextField>
                  </Grid>
                  <Grid size={{ xs: 12, sm: 6 }}>
                    <TextField
                      label="Nombre técnico (minúsculas y _)"
                      value={name}
                      onChange={(e) => setName(e.target.value)}
                      fullWidth
                    />
                  </Grid>
                  <Grid size={{ xs: 12, sm: 6 }}>
                    <TextField
                      select
                      label="Categoría Meta"
                      value={category}
                      onChange={(e) => setCategory(e.target.value)}
                      fullWidth
                    >
                      <MenuItem value="UTILITY">UTILITY (Transaccional / Pedidos)</MenuItem>
                      <MenuItem value="MARKETING">MARKETING (Promociones)</MenuItem>
                      <MenuItem value="AUTHENTICATION">AUTHENTICATION (Códigos OTP)</MenuItem>
                    </TextField>
                  </Grid>
                  <Grid size={{ xs: 12, sm: 6 }}>
                    <TextField
                      select
                      label="Idioma"
                      value={language}
                      onChange={(e) => setLanguage(e.target.value)}
                      fullWidth
                    >
                      <MenuItem value="es">Español (es)</MenuItem>
                      <MenuItem value="es_MX">Español México (es_MX)</MenuItem>
                      <MenuItem value="en_US">English US (en_US)</MenuItem>
                    </TextField>
                  </Grid>
                </Grid>

                <TextField
                  label="Encabezado (Header opcional)"
                  value={headerText}
                  onChange={(e) => setHeaderText(e.target.value)}
                  fullWidth
                />
                <TextField
                  label="Cuerpo del mensaje (usa {{1}}, {{2}} para variables)"
                  value={bodyText}
                  onChange={(e) => setBodyText(e.target.value)}
                  multiline
                  rows={3}
                  fullWidth
                />
                <TextField
                  label="Valores de ejemplo para Meta (separados por coma)"
                  value={examplesText}
                  onChange={(e) => setExamplesText(e.target.value)}
                  helperText="Meta exige ejemplos reales si el cuerpo tiene variables {{1}}, {{2}}."
                  fullWidth
                />
                <TextField
                  label="Pie de mensaje (Footer opcional)"
                  value={footerText}
                  onChange={(e) => setFooterText(e.target.value)}
                  fullWidth
                />

                <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
                  <Button
                    variant="outlined"
                    startIcon={<SaveOutlinedIcon />}
                    disabled={busy || !channelId}
                    onClick={() => handleCreate(false)}
                  >
                    Guardar Borrador (Local)
                  </Button>
                  <Button
                    variant="contained"
                    startIcon={<PublishOutlinedIcon />}
                    disabled={busy || !channelId}
                    onClick={() => handleCreate(true)}
                  >
                    Crear y Publicar a Meta
                  </Button>
                </Stack>
              </Stack>
            </CardContent>
          </Card>
        </Grid>

        <Grid size={{ xs: 12, md: 5 }}>
          <Card sx={{ height: '100%', bgcolor: '#ECE5DD' }}>
            <CardContent>
              <Typography variant="subtitle2" fontWeight={700} color="#075E54" gutterBottom>
                Vista previa en WhatsApp
              </Typography>
              <Box
                sx={{
                  bgcolor: '#FFFFFF',
                  borderRadius: 2.5,
                  p: 2,
                  mt: 1.5,
                  boxShadow: '0 2px 6px rgba(0,0,0,0.08)',
                }}
              >
                {headerText && (
                  <Typography variant="subtitle2" fontWeight={700} sx={{ mb: 0.75 }}>
                    {headerText}
                  </Typography>
                )}
                <Typography variant="body2" sx={{ whiteSpace: 'pre-wrap' }}>
                  {bodyText}
                </Typography>
                {footerText && (
                  <Typography variant="caption" color="text.secondary" display="block" sx={{ mt: 1 }}>
                    {footerText}
                  </Typography>
                )}
                <Typography variant="caption" color="text.secondary" display="block" textAlign="right" sx={{ mt: 0.5 }}>
                  19:30 ✓✓
                </Typography>
              </Box>
              <Alert severity="info" sx={{ mt: 2 }}>
                Las plantillas publicadas entran en estado <strong>PENDING</strong> mientras Meta las revisa (de
                segundos a minutos). Una vez en <strong>APPROVED</strong> pueden enviarse fuera de la ventana de 24h.
              </Alert>
            </CardContent>
          </Card>
        </Grid>
      </Grid>

      <Card>
        <CardContent>
          <Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ mb: 2 }}>
            <Typography variant="h6">Plantillas Registradas ({templates.length})</Typography>
            <Button
              variant="outlined"
              startIcon={<SyncOutlinedIcon />}
              onClick={handleSync}
              disabled={busy || !channelId}
            >
              Sincronizar en vivo con Meta
            </Button>
          </Stack>
          <TableContainer tabIndex={0} role="region" aria-label="Tabla de plantillas de WhatsApp" sx={{ maxHeight: 380, overflowX: 'auto' }}>
            <Table stickyHeader size="small" aria-label="Plantillas de WhatsApp">
              <TableHead>
                <TableRow>
                  <TableCell>Nombre</TableCell>
                  <TableCell>Categoría</TableCell>
                  <TableCell>Idioma</TableCell>
                  <TableCell>Estado Meta</TableCell>
                  <TableCell>Acción</TableCell>
                </TableRow>
              </TableHead>
              <TableBody>
                {templates.map((tpl) => (
                  <TableRow key={tpl.id} hover>
                    <TableCell>
                      <Typography variant="body2" fontWeight={600}>
                        {tpl.name}
                      </Typography>
                      {tpl.rejection_reason && (
                        <Typography variant="caption" color="error">
                          Motivo rechazo: {tpl.rejection_reason}
                        </Typography>
                      )}
                    </TableCell>
                    <TableCell>{tpl.category}</TableCell>
                    <TableCell>{tpl.language}</TableCell>
                    <TableCell>
                      <Chip size="small" color={statusColor(tpl.status)} label={tpl.status} />
                    </TableCell>
                    <TableCell>
                      {tpl.status === 'DRAFT' ? (
                        <Button
                          size="small"
                          variant="contained"
                          onClick={() => handlePublishExisting(tpl.id)}
                          disabled={busy}
                        >
                          Publicar a Meta
                        </Button>
                      ) : (
                        <Typography variant="caption" color="text.secondary">
                          ID: {tpl.meta_template_id || 'Sincronizada'}
                        </Typography>
                      )}
                    </TableCell>
                  </TableRow>
                ))}
                {templates.length === 0 && (
                  <TableRow>
                    <TableCell colSpan={5} align="center">
                      Haz clic en &quot;Sincronizar en vivo con Meta&quot; para traer tus plantillas reales o crea una nueva.
                    </TableCell>
                  </TableRow>
                )}
              </TableBody>
            </Table>
          </TableContainer>
        </CardContent>
      </Card>
    </Stack>
  );
};
