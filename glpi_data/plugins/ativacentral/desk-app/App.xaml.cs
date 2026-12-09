using System;
using System.Threading;
using System.Windows;

namespace AtivaAtendimento
{
    public partial class App : Application
    {
        private Mutex mutex;

        protected override void OnStartup(StartupEventArgs e)
        {
            base.OnStartup(e);
            // Uma janela so: abrir de novo traz a que ja esta aberta para a frente.
            mutex = new Mutex(true, "AtivaAtendimento.Single", out bool first);
            if (!first)
            {
                NativeMethods.BringExistingToFront();
                Shutdown();
                return;
            }
            DispatcherUnhandledException += (s, ex) =>
            {
                MessageBox.Show(ex.Exception.Message, "Ativa Atendimento", MessageBoxButton.OK, MessageBoxImage.Warning);
                ex.Handled = true;
            };
            var settings = Settings.Load(e.Args);
            var client = new GlpiClient(settings);
            var main = new MainWindow(settings, client);
            main.Start();
        }

        protected override void OnExit(ExitEventArgs e)
        {
            try { mutex?.ReleaseMutex(); } catch { }
            base.OnExit(e);
        }
    }
}
