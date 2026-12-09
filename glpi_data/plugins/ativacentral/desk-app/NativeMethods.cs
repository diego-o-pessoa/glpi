using System;
using System.Runtime.InteropServices;

namespace AtivaAtendimento
{
    internal static class NativeMethods
    {
        [DllImport("user32.dll")]
        private static extern bool PostMessage(IntPtr hWnd, int msg, IntPtr wParam, IntPtr lParam);

        [DllImport("user32.dll", CharSet = CharSet.Unicode)]
        private static extern int RegisterWindowMessage(string message);

        public static readonly int ShowMessage = RegisterWindowMessage("AtivaAtendimento.Show");

        /// <summary>Avisa a janela ja aberta (mensagem para todas as janelas).</summary>
        public static void BringExistingToFront()
        {
            PostMessage((IntPtr)0xffff, ShowMessage, IntPtr.Zero, IntPtr.Zero);
        }
    }
}
