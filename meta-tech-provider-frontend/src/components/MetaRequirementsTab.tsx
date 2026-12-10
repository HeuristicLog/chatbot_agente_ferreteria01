import React from 'react';
import {
  Alert,
  Card,
  CardContent,
  Chip,
  Grid,
  List,
  ListItem,
  ListItemIcon,
  ListItemText,
  Stack,
  Typography,
} from '@mui/material';
import CheckCircleOutlineIcon from '@mui/icons-material/CheckCircleOutline';
import SecurityOutlinedIcon from '@mui/icons-material/SecurityOutlined';
import VideocamOutlinedIcon from '@mui/icons-material/VideocamOutlined';
import LanguageOutlinedIcon from '@mui/icons-material/LanguageOutlined';

export const MetaRequirementsTab: React.FC = () => {
  return (
    <Stack spacing={3}>
      <Alert severity="info">
        Guía oficial paso a paso para certificar tu plataforma como <strong>Meta Tech Provider</strong> sin rechazos
        en el App Review.
      </Alert>

      <Grid container spacing={3}>
        <Grid size={{ xs: 12, md: 6 }}>
          <Card sx={{ height: '100%' }}>
            <CardContent>
              <Stack direction="row" spacing={1} alignItems="center" sx={{ mb: 1.5 }}>
                <LanguageOutlinedIcon color="primary" />
                <Typography variant="h6">1. Dominios y Certificados SSL/TLS Obligatorios</Typography>
              </Stack>
              <List dense>
                <ListItem>
                  <ListItemIcon><CheckCircleOutlineIcon color="success" /></ListItemIcon>
                  <ListItemText
                    primary="Dominio propio con HTTPS (ej. api.tuempresa.com)"
                    secondary="Meta NO acepta localhost, direcciones IP directas ni HTTP plano."
                  />
                </ListItem>
                <ListItem>
                  <ListItemIcon><CheckCircleOutlineIcon color="success" /></ListItemIcon>
                  <ListItemText
                    primary="Certificado SSL/TLS emitido por CA reconocida"
                    secondary="Usa Let's Encrypt, Cloudflare, DigiCert o Sectigo (TLS 1.2/1.3). Meta rechaza certificados autofirmados."
                  />
                </ListItem>
                <ListItem>
                  <ListItemIcon><CheckCircleOutlineIcon color="success" /></ListItemIcon>
                  <ListItemText
                    primary="URLs públicas legales (200 OK sin login)"
                    secondary="Política de Privacidad (/politica-privacidad) y Eliminación de Datos en App Settings > Basic."
                  />
                </ListItem>
                <ListItem>
                  <ListItemIcon><CheckCircleOutlineIcon color="success" /></ListItemIcon>
                  <ListItemText
                    primary="Verificación Comercial (Business Verification)"
                    secondary="Documento legal/RUC, dirección física, correo corporativo del mismo dominio y sitio web activo."
                  />
                </ListItem>
              </List>
            </CardContent>
          </Card>
        </Grid>

        <Grid size={{ xs: 12, md: 6 }}>
          <Card sx={{ height: '100%' }}>
            <CardContent>
              <Stack direction="row" spacing={1} alignItems="center" sx={{ mb: 1.5 }}>
                <VideocamOutlinedIcon color="secondary" />
                <Typography variant="h6">2. ¿Por qué Meta exige enviar 2 Videos en App Review?</Typography>
              </Stack>
              <Typography variant="body2" color="text.secondary" sx={{ mb: 1.5 }}>
                El equipo revisor humano de Meta necesita comprobar que tu aplicación realmente entrega valor y no
                abusa de permisos avanzados. Debes grabar tu pantalla usando esta misma consola:
              </Typography>
              <List dense>
                <ListItem>
                  <ListItemIcon><Chip label="Video 1" size="small" color="primary" /></ListItemIcon>
                  <ListItemText
                    primary="Permiso: whatsapp_business_messaging"
                    secondary="Inicia sesión aquí -> pestaña Mensajes y Monitor -> envía un mensaje real y muestra en pantalla cómo llega a WhatsApp Web o celular."
                  />
                </ListItem>
                <ListItem>
                  <ListItemIcon><Chip label="Video 2" size="small" color="secondary" /></ListItemIcon>
                  <ListItemText
                    primary="Permiso: whatsapp_business_management"
                    secondary="Abre la pestaña Plantillas -> crea una plantilla con vista previa -> haz clic en 'Publicar a Meta' y muestra el listado actualizado."
                  />
                </ListItem>
              </List>
            </CardContent>
          </Card>
        </Grid>

        <Grid size={{ xs: 12 }}>
          <Card>
            <CardContent>
              <Stack direction="row" spacing={1} alignItems="center" sx={{ mb: 1.5 }}>
                <SecurityOutlinedIcon color="primary" />
                <Typography variant="h6">3. Seguridad, Colas sin Redis y Catálogo de Errores Cubiertos</Typography>
              </Stack>
              <Grid container spacing={2}>
                <Grid size={{ xs: 12, sm: 4 }}>
                  <Typography variant="subtitle2" fontWeight={700}>Encriptación &amp; Auth</Typography>
                  <Typography variant="body2" color="text.secondary">
                    Todas las llaves (App Secret, Verify Token, Access Token por canal) se cifran con AES-256-CBC +
                    HMAC-SHA256. Login con Sanctum + bloqueo anti fuerza bruta (5 intentos/min).
                  </Typography>
                </Grid>
                <Grid size={{ xs: 12, sm: 4 }}>
                  <Typography variant="subtitle2" fontWeight={700}>Colas Nativas Laravel (PostgreSQL)</Typography>
                  <Typography variant="body2" color="text.secondary">
                    Sin dependencia de Redis. Usa <code>QUEUE_CONNECTION=database</code> con reintentos automáticos
                    (5s, 15s, 60s) y cumplimiento de respuesta &lt;5s exigida por Meta.
                  </Typography>
                </Grid>
                <Grid size={{ xs: 12, sm: 4 }}>
                  <Typography variant="subtitle2" fontWeight={700}>Cloud API vs Coexistencia</Typography>
                  <Typography variant="body2" color="text.secondary">
                    Cloud API (80-1,000 mps, requiere <code>/register</code>) y Coexistencia (WhatsApp Business App +
                    API simultáneo, omite <code>/register</code>, tope 20 mps, escucha <code>smb_message_echoes</code>).
                  </Typography>
                </Grid>
              </Grid>
            </CardContent>
          </Card>
        </Grid>
      </Grid>
    </Stack>
  );
};
