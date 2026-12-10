import { alpha, createTheme } from '@mui/material/styles';

export const theme = createTheme({
  palette: {
    mode: 'light',
    primary: {
      main: '#0D7A6F',
      dark: '#095A52',
      light: '#14B8A6',
      contrastText: '#FFFFFF',
    },
    secondary: {
      main: '#EA580C',
      dark: '#C2410C',
      light: '#FB923C',
      contrastText: '#FFFFFF',
    },
    success: {
      main: '#15803D',
      light: '#DCFCE7',
    },
    warning: {
      main: '#B45309',
      light: '#FEF3C7',
    },
    error: {
      main: '#DC2626',
      light: '#FEE2E2',
    },
    background: {
      default: '#F1F5F9',
      paper: '#FFFFFF',
    },
    text: {
      primary: '#0F172A',
      secondary: '#475569',
    },
    divider: 'rgba(15, 23, 42, 0.08)',
  },
  typography: {
    fontFamily: '"Inter", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif',
    h4: { fontWeight: 800, letterSpacing: '-0.025em' },
    h5: { fontWeight: 800, letterSpacing: '-0.02em' },
    h6: { fontWeight: 700, letterSpacing: '-0.015em' },
    subtitle1: { fontWeight: 600 },
    subtitle2: { fontWeight: 600 },
    button: { textTransform: 'none', fontWeight: 600 },
  },
  shape: {
    borderRadius: 14,
  },
  components: {
    MuiCssBaseline: {
      styleOverrides: {
        html: {
          scrollPaddingTop: '5.5rem',
          WebkitTextSizeAdjust: '100%',
        },
        body: {
          overflowWrap: 'break-word',
          backgroundColor: '#F1F5F9',
        },
        'h1, h2, h3, h4, h5, h6': {
          textWrap: 'balance',
        },
        'p, li': {
          textWrap: 'pretty',
        },
        'a, code': {
          overflowWrap: 'anywhere',
        },
        '@media (pointer: coarse)': {
          'button, [role="button"], input:not([type="checkbox"]):not([type="radio"])': {
            minBlockSize: '44px',
          },
        },
      },
    },
    MuiCard: {
      styleOverrides: {
        root: {
          borderRadius: 16,
          border: '1px solid rgba(15, 23, 42, 0.08)',
          boxShadow: '0 1px 3px rgba(15, 23, 42, 0.04), 0 6px 16px -6px rgba(15, 23, 42, 0.06)',
          backgroundImage: 'none',
        },
      },
    },
    MuiButton: {
      styleOverrides: {
        root: {
          borderRadius: 10,
          paddingInline: 18,
          minHeight: 40,
          boxShadow: 'none',
          '&:hover': {
            boxShadow: '0 4px 12px rgba(13, 122, 111, 0.22)',
          },
        },
        containedPrimary: {
          background: 'linear-gradient(135deg, #0D7A6F 0%, #095A52 100%)',
        },
      },
    },
    MuiTextField: {
      defaultProps: {
        size: 'small',
      },
    },
    MuiOutlinedInput: {
      styleOverrides: {
        root: {
          borderRadius: 10,
          backgroundColor: '#FFFFFF',
          '&.Mui-focused .MuiOutlinedInput-notchedOutline': {
            borderWidth: 2,
          },
        },
      },
    },
    MuiChip: {
      styleOverrides: {
        root: {
          fontWeight: 600,
          borderRadius: 8,
        },
      },
    },
    MuiTableHead: {
      styleOverrides: {
        root: {
          '& .MuiTableCell-head': {
            backgroundColor: '#F8FAFC',
            color: '#475569',
            fontWeight: 700,
            fontSize: '0.75rem',
            textTransform: 'uppercase',
            letterSpacing: '0.04em',
            borderBottom: '1px solid rgba(15, 23, 42, 0.08)',
          },
        },
      },
    },
    MuiListItemButton: {
      styleOverrides: {
        root: {
          borderRadius: 10,
          marginBlock: 2,
          '&[aria-current="page"]': {
            backgroundColor: alpha('#0D7A6F', 0.1),
            color: '#095A52',
            fontWeight: 700,
            boxShadow: 'inset 3px 0 0 #0D7A6F',
            '& .MuiListItemIcon-root': {
              color: '#0D7A6F',
            },
          },
        },
      },
    },
  },
});
