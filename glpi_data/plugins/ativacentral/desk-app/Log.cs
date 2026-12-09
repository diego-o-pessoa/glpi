using System;
using System.IO;

namespace AtivaAtendimento
{
    /// <summary>Registro simples para diagnostico em %LOCALAPPDATA%\AtivaAtendimento\log.txt.</summary>
    internal static class Log
    {
        private static readonly object Gate = new object();

        public static void Write(string line)
        {
            try
            {
                lock (Gate)
                {
                    Directory.CreateDirectory(Settings.DataDir);
                    var file = Path.Combine(Settings.DataDir, "log.txt");
                    if (File.Exists(file) && new FileInfo(file).Length > 512 * 1024) File.Delete(file);
                    File.AppendAllText(file, DateTime.Now.ToString("yyyy-MM-dd HH:mm:ss") + "  " + line + Environment.NewLine);
                }
            }
            catch
            {
                // sem log: segue
            }
        }
    }
}
