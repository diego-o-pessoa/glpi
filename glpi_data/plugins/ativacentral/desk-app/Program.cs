using System;
using System.Threading;
using System.Windows.Forms;

namespace AtivaAtendimento
{
    internal static class Program
    {
        [STAThread]
        private static void Main(string[] args)
        {
            // Uma janela so: abrir de novo traz a que ja esta aberta para a frente.
            using (var mutex = new Mutex(true, "AtivaAtendimento.Single", out bool first))
            {
                if (!first)
                {
                    NativeMethods.BringExistingToFront();
                    return;
                }
                Application.EnableVisualStyles();
                Application.SetCompatibleTextRenderingDefault(false);
                Application.Run(new MainForm(Settings.Load(args)));
            }
        }
    }
}
